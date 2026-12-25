<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\RunningCopy;
use App\Runner\RunnerLock;
use App\Storage\DataFolder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class ServeCommandTest extends TestCase
{
    private string $folder;
    /** @var list<Process> */
    private array $copies = [];

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach ($this->copies as $copy) {
            $copy->stop(10);
        }
        (new Filesystem())->remove($this->folder);
    }

    public function testItServesTheRunnersDataToThisComputerOnly(): void
    {
        $port = $this->freePort();
        $server = $this->serve($port);

        self::assertStringContainsString('No projects yet.', $this->page($port));
        self::assertFileExists($this->folder.'/ticket-runner.sqlite');
        self::assertTrue($this->waitFor($this->runnerWorks(...)), 'It starts the runner too.');

        // 127.0.0.2 is this computer too, but another address. A server on every address would answer there.
        self::assertFalse(@stream_socket_client('tcp://127.0.0.2:'.$port, timeout: 2));

        $processes = $this->processes();
        self::assertCount(2, $processes);
        $server->signal(\SIGINT);
        self::assertSame(0, $server->wait());
        self::assertSame([], array_filter($processes, $this->isAlive(...)), 'No process is left.');
        self::assertFalse($this->runnerWorks());
        self::assertFalse(@stream_socket_client('tcp://127.0.0.1:'.$port, timeout: 2));
    }

    public function testASecondCopyOnlyTellsWhereTheFirstIs(): void
    {
        $port = $this->freePort();
        $this->serve($port);
        $this->page($port);
        $processes = $this->processes();

        // No command is the same as "serve".
        $second = $this->app();
        self::assertSame(0, $second->wait());
        self::assertStringContainsString('already running at http://127.0.0.1:'.$port, $second->getOutput());
        self::assertSame($processes, $this->processes());
    }

    public function testItStartsADeadProcessAgain(): void
    {
        $port = $this->freePort();
        $this->serve($port);
        $this->page($port);
        self::assertTrue($this->waitFor($this->runnerWorks(...)));
        $dead = $this->processes();
        self::assertCount(2, $dead);
        foreach ($dead as $pid) {
            posix_kill($pid, \SIGKILL);
        }

        self::assertTrue($this->waitFor(fn (): bool => 2 === \count(array_diff($this->processes(), $dead)), 20));
        self::assertStringContainsString('No projects yet.', $this->page($port));
        self::assertTrue($this->waitFor($this->runnerWorks(...)));
    }

    public function testItClearsUpAfterACopyThatWasKilled(): void
    {
        $port = $this->freePort();
        $killed = $this->serve($port);
        $this->page($port);
        self::assertTrue($this->waitFor(fn (): bool => 2 === \count($this->processes())));
        $left = $this->processes();
        $killed->signal(\SIGKILL);
        $this->waitFor(static fn (): bool => !$killed->isRunning());
        self::assertSame($left, array_values(array_filter($left, $this->isAlive(...))));

        $this->serve($port);
        self::assertTrue($this->waitFor(fn (): bool => 2 === \count(array_diff($this->processes(), $left)), 20));
        self::assertSame([], array_filter($left, $this->isAlive(...)));
    }

    public function testItDoesNotStopAProcessThatOnlyHasTheSameNumber(): void
    {
        $other = new Process(['sleep', '30']);
        $other->start();
        $copy = new RunningCopy(new DataFolder($this->folder));
        self::assertTrue($copy->start());
        $copy->note('http://127.0.0.1:1', [(int) $other->getPid() => "php\0work"]);
        $copy->stopLeftovers();
        self::assertTrue($other->isRunning());
        $other->stop(0);
        $copy->end();
    }

    public function testABusyPortGivesAClearMessage(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = $this->portOf($socket);

        $server = $this->serve($port);
        self::assertSame(1, $server->wait());
        self::assertStringContainsString('Port '.$port.' cannot be used.', $server->getOutput().$server->getErrorOutput());
        self::assertSame([], $this->processes());
    }

    public function testDataFromANewerVersionIsRefusedWithAReason(): void
    {
        mkdir($this->folder);
        new \PDO('sqlite:'.$this->folder.'/ticket-runner.sqlite')->exec('PRAGMA user_version = 9999');
        $server = $this->serve($this->freePort());
        self::assertSame(1, $server->wait());
        self::assertStringContainsString('saved by a newer version', $server->getOutput().$server->getErrorOutput());
        self::assertSame([], $this->processes());
    }

    public function testWithoutAChosenPortItTakesTheNextFreeOne(): void
    {
        // It may be in use already, which is as good.
        $socket = @stream_socket_server('tcp://127.0.0.1:47800');
        $this->app();
        $copy = new RunningCopy(new DataFolder($this->folder));
        self::assertTrue($this->waitFor(static fn (): bool => null !== $copy->address()));
        self::assertMatchesRegularExpression('~^http://127\.0\.0\.1:4780[1-9]$~', (string) $copy->address());
        if (false !== $socket) {
            fclose($socket);
        }
    }

    private function serve(int $port): Process
    {
        return $this->app('serve', '--port', (string) $port);
    }

    private function app(string ...$arguments): Process
    {
        $process = new Process([\PHP_BINARY, __DIR__.'/../../bin/console', ...array_values($arguments)], env: ['APP_ENV' => 'test', 'TICKET_RUNNER_DATA' => $this->folder]);
        $process->start();
        $this->copies[] = $process;

        return $process;
    }

    private function page(int $port): string
    {
        $page = false;
        $this->waitFor(static function () use (&$page, $port): bool {
            return false !== $page = @file_get_contents('http://127.0.0.1:'.$port.'/');
        }, 20);

        return (string) $page;
    }

    private function runnerWorks(): bool
    {
        return new RunnerLock(new DataFolder($this->folder))->isHeld();
    }

    /**
     * @return list<int>
     */
    private function processes(): array
    {
        $said = json_decode((string) @file_get_contents($this->folder.'/serve.lock'), true);

        return \is_array($said) && \is_array($said['processes'] ?? null) ? array_values(array_filter(array_keys($said['processes']), is_int(...))) : [];
    }

    private function isAlive(int $pid): bool
    {
        // One that ended, but whose parent was killed, can stay in the list without a command.
        return '' !== (string) @file_get_contents('/proc/'.$pid.'/cmdline');
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = $this->portOf($socket);
        fclose($socket);

        return $port;
    }

    /**
     * @param resource $socket
     */
    private function portOf($socket): int
    {
        return (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    }

    /**
     * @param \Closure(): bool $isTrue
     */
    private function waitFor(\Closure $isTrue, int $seconds = 10): bool
    {
        for ($try = 0; $try < $seconds * 10; ++$try) {
            if ($isTrue()) {
                return true;
            }
            usleep(100_000);
        }

        return false;
    }
}
