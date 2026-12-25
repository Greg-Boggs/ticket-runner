<?php

declare(strict_types=1);

namespace App\Storage;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The one SQLite file. It is created and upgraded on first use.
 */
final class Database
{
    private ?\PDO $pdo = null;
    /** How many copies from before an upgrade to keep. */
    private const int COPIES = 3;

    private bool $inTransaction = false;

    public function __construct(
        private readonly DataFolder $folder,
        #[Autowire('%kernel.project_dir%/migrations')]
        private readonly string $migrations,
    ) {
    }

    public function file(): string
    {
        return $this->folder->path().'/ticket-runner.sqlite';
    }

    /**
     * Opens the file, and upgrades it if an older version of the app wrote it. This also happens at the first query.
     */
    public function prepare(): void
    {
        $this->pdo();
    }

    /**
     * @param array<string, scalar|null> $values
     *
     * @return list<array<string, scalar|null>>
     */
    public function select(string $sql, array $values = []): array
    {
        /** @var list<array<string, scalar|null>> $rows */
        $rows = $this->execute($sql, $values)->fetchAll();

        return $rows;
    }

    /**
     * @param array<string, scalar|null> $values
     *
     * @return int how many rows changed
     */
    public function run(string $sql, array $values = []): int
    {
        return $this->execute($sql, $values)->rowCount();
    }

    /**
     * @param array<string, scalar|null> $values
     */
    public function insert(string $table, array $values): int
    {
        $names = array_keys($values);
        $this->execute(\sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $names), implode(', :', $names)), $values);

        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * Takes the write lock at the start, so what is read inside cannot change before it is written.
     * A transaction inside another one becomes part of it.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        if ($this->inTransaction) {
            return $work();
        }
        $pdo = $this->pdo();
        $this->inTransaction = true;
        try {
            return self::locked($pdo, $work);
        } finally {
            $this->inTransaction = false;
        }
    }

    /**
     * @param array<string, scalar|null> $values
     */
    private function execute(string $sql, array $values): \PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        foreach ($values as $name => $value) {
            $statement->bindValue(':'.$name, \is_bool($value) ? (int) $value : $value, match (true) {
                null === $value => \PDO::PARAM_NULL,
                \is_int($value), \is_bool($value) => \PDO::PARAM_INT,
                default => \PDO::PARAM_STR,
            });
        }
        $statement->execute();

        return $statement;
    }

    private function pdo(): \PDO
    {
        return $this->pdo ??= $this->open();
    }

    private function open(): \PDO
    {
        $folder = $this->folder->path();
        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new \RuntimeException(\sprintf('Cannot create the data folder "%s".', $folder));
        }
        // SQLite does not wait its turn when it switches to WAL, so two processes starting together need this lock.
        $lock = fopen($folder.'/setup.lock', 'c');
        if (false === $lock || !flock($lock, \LOCK_EX)) {
            throw new \RuntimeException(\sprintf('Cannot write to the data folder "%s".', $folder));
        }
        try {
            return $this->connect();
        } finally {
            fclose($lock);
        }
    }

    private function connect(): \PDO
    {
        $file = $this->file();
        if (!is_file($file)) {
            // SQLite gives its extra files the same permissions as this one.
            touch($file);
            chmod($file, 0600);
        }

        $pdo = new \PDO('sqlite:'.$file, options: [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 10000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->migrate($pdo);

        return $pdo;
    }

    private function migrate(\PDO $pdo): void
    {
        $steps = [];
        foreach (glob($this->migrations.'/*.sql') ?: [] as $path) {
            $steps[(int) basename($path)] = $path;
        }
        ksort($steps);
        $latest = array_key_last($steps) ?? 0;

        $before = self::version($pdo);
        if ($before === $latest) {
            return;
        }
        if ($before > 0 && $before < $latest) {
            $this->copy($pdo, $before);
        }
        self::locked($pdo, static function () use ($pdo, $steps, $latest): void {
            // Read again under the lock, because the web server and the runner can start together.
            $current = self::version($pdo);
            if ($current > $latest) {
                throw new \RuntimeException('Your data was saved by a newer version of Ticket Runner. Update the app to open it.');
            }
            foreach ($steps as $version => $path) {
                if ($version > $current) {
                    $pdo->exec((string) file_get_contents($path));
                    $pdo->exec('PRAGMA user_version = '.$version);
                }
            }
        });
    }

    /**
     * An upgrade that fails changes nothing. The copy is for one that works, but that you want to go back from.
     */
    private function copy(\PDO $pdo, int $version): void
    {
        $new = $this->file().'.new';
        @unlink($new);
        touch($new);
        chmod($new, 0600);
        $pdo->prepare('VACUUM INTO ?')->execute([$new]);
        rename($new, \sprintf('%s.before-%03d', $this->file(), $version + 1));

        $copies = glob($this->file().'.before-*') ?: [];
        sort($copies);
        foreach (\array_slice($copies, 0, -self::COPIES) as $old) {
            unlink($old);
        }
    }

    private static function version(\PDO $pdo): int
    {
        $result = $pdo->query('PRAGMA user_version');
        $version = false === $result ? null : $result->fetchColumn();

        return is_numeric($version) ? (int) $version : 0;
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private static function locked(\PDO $pdo, callable $work): mixed
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $pdo->exec('COMMIT');

            return $result;
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }
}
