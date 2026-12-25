<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\UpdateCommand;
use App\Runner\RunnerLock;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\GoStore;
use App\Storage\ProjectStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The update itself is install.sh, which has its own test. packaging/smoke-test.sh does both with the real program.
 */
final class UpdateCommandTest extends TestCase
{
    public function testItDoesNotInterruptAStep(): void
    {
        $data = new DataFolder(sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6)));
        $database = new Database($data, __DIR__.'/../../migrations');
        new ProjectStore($database, new MockClock())->add('Shop', 'example/shop', '/shop', 'someone');
        $command = new CommandTester(new UpdateCommand(new RunnerLock($data), $database, '/no/such/script'));
        $say = static function () use ($command): string {
            self::assertSame(1, $command->execute([]));

            return $command->getDisplay();
        };
        try {
            new GoStore($database)->busy(1, true);
            self::assertStringContainsString('runs from its source code', $say(), 'It was busy when it was killed, but is not now.');
            $runner = new RunnerLock($data);
            $runner->acquire();
            self::assertStringContainsString('in the middle of a step', $say());
            new GoStore($database)->busy(1, false);
            self::assertStringContainsString('runs from its source code', $say());
            $runner->release();
        } finally {
            new Filesystem()->remove($data->path());
        }
    }
}
