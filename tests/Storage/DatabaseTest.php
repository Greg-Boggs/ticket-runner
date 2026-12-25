<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Go\StopAt;
use App\Runner\AgentStep;
use App\Runner\StepSetting;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\GoStore;
use App\Storage\JobStore;
use App\Storage\ProjectStore;
use App\Storage\StepSettingStore;
use App\T3\AgentChoice;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class DatabaseTest extends TestCase
{
    private const string MIGRATIONS = __DIR__.'/../../migrations';

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->folder);
    }

    public function testAJobKeepsEverythingThatWasAsked(): void
    {
        $database = $this->database();
        $clock = new MockClock('2027-01-02 03:04:05', 'America/Los_Angeles');
        $jobs = new JobStore($database, $clock);
        $ticket = $this->ticket($database);

        $job = $jobs->start($ticket, 'build', 1, "Do it.\n100% é", 'codex', 'some-model', 'high');
        $jobs->useThread($job, 'thread-1');
        $clock->sleep(90);
        $jobs->finish($job, 'completed', ['pr' => 7]);

        self::assertSame([[
            'id' => $job,
            'ticket_id' => $ticket,
            'step' => 'build',
            'attempt' => 1,
            'prompt' => "Do it.\n100% é",
            'agent' => 'codex',
            'model' => 'some-model',
            'effort' => 'high',
            'thread' => 'thread-1',
            'outcome' => 'completed',
            'result' => '{"pr":7}',
            'started_at' => '2027-01-02T11:04:05.000Z',
            'ended_at' => '2027-01-02T11:05:35.000Z',
            'visit' => 0,
            'commit_before' => null,
            'runs_before' => null,
            'limited_run' => null,
            'limited_at' => null,
            'limit_resets_at' => null,
            'paused_seconds' => 0,
            'epic' => null,
        ]], $jobs->forTicket($ticket));

        $this->expectException(\LogicException::class);
        $jobs->finish($job, 'failed', null);
    }

    public function testANewFileIsReadableOnlyByItsOwner(): void
    {
        $database = $this->database();
        $this->ticket($database);

        self::assertSame(0700, fileperms($this->folder) & 0777);
        foreach (glob($database->file().'*') ?: [] as $file) {
            self::assertSame(0600, fileperms($file) & 0777, $file);
        }
    }

    public function testTicketsQueueUpInOrder(): void
    {
        $database = $this->database();
        $projects = new ProjectStore($database, new MockClock());
        $project = $projects->add('Shop', 'example/shop', '/shop', 'someone');
        $projects->addTicket($project, 9, 'First', 1);
        $projects->addTicket($project, 4, 'Second', null);

        self::assertSame(
            [['number' => 9, 'position' => 1, 'state' => 'waiting'], ['number' => 4, 'position' => 2, 'state' => 'waiting']],
            $database->select('SELECT number, position, state FROM ticket ORDER BY position'),
        );
    }

    public function testAFailedTransactionChangesNothing(): void
    {
        $database = $this->database();
        try {
            $database->transaction(function () use ($database): void {
                $this->ticket($database);
                throw new \DomainException('no');
            });
        } catch (\DomainException) {
        }

        self::assertSame([], $database->select('SELECT * FROM ticket'));
    }

    public function testAnOlderFileIsUpgradedAndKeepsItsRows(): void
    {
        $migrations = $this->folder.'/migrations';
        (new Filesystem())->mirror(self::MIGRATIONS, $migrations);
        $this->ticket($this->database($migrations));

        file_put_contents($migrations.'/900_test.sql', "ALTER TABLE ticket ADD COLUMN extra TEXT NOT NULL DEFAULT 'new';");

        self::assertSame([['number' => 5, 'extra' => 'new']], $this->database($migrations)->select('SELECT number, extra FROM ticket'));

        $this->expectExceptionMessage('newer version of Ticket Runner');
        $this->database()->select('SELECT 1');
    }

    /**
     * Everything that a half finished project has, written by the version of migration 19 and read by this one.
     */
    public function testAnUpgradeInTheMiddleOfAProject(): void
    {
        $old = $this->folder.'-old';
        new Filesystem()->mkdir($old);
        foreach (glob(self::MIGRATIONS.'/*.sql') ?: [] as $file) {
            if ((int) basename($file) <= 19) {
                copy($file, $old.'/'.basename($file));
            }
        }
        $before = $this->database($old);
        $ticket = $this->ticket($before);
        $projects = new ProjectStore($before, new MockClock());
        $projects->addTicket(1, 6, 'Another', null);
        new GoStore($before)->go(1, StopAt::Project, null);
        $settings = new StepSettingStore($before);
        $settings->save(1, AgentStep::Build, new StepSetting(new AgentChoice('codex', 'some-model')));
        $settings->savePrompt(1, AgentStep::Build, 'My own prompt');
        $before->insert('template', ['step' => 'build', 'agent' => 'codex', 'model' => 'some-model', 'options' => '{}']);
        $job = new JobStore($before, new MockClock())->start($ticket, 'build', 1, 'Do it.', 'codex', 'some-model', null);
        $tables = array_column($before->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"), 'name');
        $read = static fn (Database $database): array => array_map(static fn (mixed $table): array => $database->select('SELECT * FROM '.$table), $tables);
        $rows = $read($before);
        unset($before, $projects, $settings);

        $after = $this->database();
        // A newer version may have added columns to the tables.
        $kept = array_map(static fn (array $old, array $new): array => array_map(array_intersect_key(...), $new, $old), $rows, $read($after));
        self::assertSame($rows, $kept);
        self::assertTrue(new GoStore($after)->get(1)->going);
        self::assertSame('My own prompt', new StepSettingStore($after)->prompt(1, AgentStep::Build));
        self::assertSame('Do it.', new JobStore($after, new MockClock())->get($job)['prompt']);

        $copy = $this->folder.'/ticket-runner.sqlite.before-020';
        self::assertSame(0600, fileperms($copy) & 0777);
        // The version that wrote it can still read it.
        rename($copy, $this->folder.'/ticket-runner.sqlite');
        @unlink($this->folder.'/ticket-runner.sqlite-wal');
        @unlink($this->folder.'/ticket-runner.sqlite-shm');
        self::assertSame($rows, $read($this->database($old)));
        new Filesystem()->remove($old);
    }

    public function testAFailedUpgradeLeavesTheFileAsItWas(): void
    {
        $migrations = $this->folder.'/migrations';
        (new Filesystem())->mirror(self::MIGRATIONS, $migrations);
        $this->ticket($this->database($migrations));
        file_put_contents($migrations.'/900_test.sql', 'ALTER TABLE ticket ADD COLUMN extra TEXT; SELECT * FROM nowhere;');

        try {
            $this->database($migrations)->select('SELECT 1');
            self::fail('Expected the upgrade to fail.');
        } catch (\PDOException) {
        }

        self::assertCount(1, $this->database()->select('SELECT * FROM ticket'));
        self::assertSame([], $this->database()->select("SELECT name FROM pragma_table_info('ticket') WHERE name = 'extra'"));
    }

    public function testSeveralProcessesCanWriteAtOnce(): void
    {
        $code = <<<'PHP'
            require $argv[1];
            $database = new App\Storage\Database(new App\Storage\DataFolder($argv[2]), $argv[3]);
            $projects = new App\Storage\ProjectStore($database, new Symfony\Component\Clock\NativeClock());
            for ($i = 0; $i < 50; ++$i) {
                $project = $projects->add('p', 'r'.getmypid(), (string) $i, 'someone');
                $projects->addTicket($project, 1, 't', null);
                $database->select('SELECT count(*) FROM ticket');
            }
            PHP;
        $processes = [];
        for ($i = 0; $i < 4; ++$i) {
            $processes[] = $process = new Process([\PHP_BINARY, '-r', $code, '--', __DIR__.'/../../vendor/autoload.php', $this->folder, self::MIGRATIONS]);
            $process->start();
        }
        foreach ($processes as $process) {
            self::assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
        }

        self::assertSame([['n' => 200]], $this->database()->select('SELECT count(*) AS n FROM ticket'));
    }

    public function testTheDataFolderCanBeChosen(): void
    {
        self::assertSame('/some/where', (new DataFolder('/some/where/'))->path());
        self::assertStringEndsWith('/ticket-runner', (new DataFolder())->path());
    }

    private function database(string $migrations = self::MIGRATIONS): Database
    {
        return new Database(new DataFolder($this->folder), $migrations);
    }

    private function ticket(Database $database): int
    {
        $projects = new ProjectStore($database, new MockClock());

        return $projects->addTicket($projects->add('Shop', 'example/shop', '/shop', 'someone'), 5, 'A ticket', null);
    }
}
