<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Runner\RunnerLock;
use App\Storage\DataFolder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class ServeCommandTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->folder);
    }

    public function testItServesTheRunnersDataToThisComputerOnly(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $server = new Process([\PHP_BINARY, __DIR__.'/../../bin/console', 'serve', '--port', (string) $port], env: ['APP_ENV' => 'test', 'TICKET_RUNNER_DATA' => $this->folder]);
        $server->start();
        try {
            $page = false;
            for ($try = 0; $try < 100 && false === $page; ++$try) {
                usleep(100_000);
                $page = @file_get_contents('http://127.0.0.1:'.$port.'/');
            }
            self::assertStringContainsString('No projects yet.', (string) $page);
            self::assertFileExists($this->folder.'/ticket-runner.sqlite');

            $lock = new RunnerLock(new DataFolder($this->folder));
            for ($try = 0; $try < 100 && !$lock->isHeld(); ++$try) {
                usleep(100_000);
            }
            self::assertTrue($lock->isHeld(), 'It starts the runner too.');

            // 127.0.0.2 is this computer too, but another address. A server on every address would answer there.
            self::assertFalse(@stream_socket_client('tcp://127.0.0.2:'.$port, timeout: 2));
        } finally {
            $server->signal(\SIGTERM);
            $server->wait();
        }
        self::assertFalse(new RunnerLock(new DataFolder($this->folder))->isHeld(), 'The runner stops with the command.');
        self::assertFalse(@stream_socket_client('tcp://127.0.0.1:'.$port, timeout: 2), 'The web server stops with the command.');
    }
}
