<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

final class ApplicationTest extends TestCase
{
    public function testItTellsTheVersionOfABuiltProgram(): void
    {
        $folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->mkdir($folder);
        $kernel = self::createStub(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn($folder);
        try {
            self::assertSame('Ticket Runner development version', new Application($kernel)->getLongVersion());

            $files->dumpFile($folder.'/VERSION', "0.1.0\n");
            self::assertSame('Ticket Runner 0.1.0', new Application($kernel)->getLongVersion());
        } finally {
            $files->remove($folder);
        }
    }
}
