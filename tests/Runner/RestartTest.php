<?php

declare(strict_types=1);

namespace App\Tests\Runner;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * Kills the real command around everything it does outside itself, and starts it again each time.
 */
final class RestartTest extends TestCase
{
    private const array ONCE = ['build' => 1, 'close' => 1, 'comment' => 1, 'fix_conflict' => 1, 'fix_review' => 1, 'fix_tests' => 1, 'merge' => 1, 'review' => 1, 'reviewing' => 1];

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->shell('git init -q -b main server && cd server && git config user.email a@example.com && git config user.name A && git commit -q --allow-empty -m one && cd .. && mkdir example && ln -s ../server example/shop.git && git clone -q example/shop.git shop && git -C shop remote set-url origin "$PWD/example/shop.git"');
        file_put_contents($this->folder.'/world.json', '{"threads":{},"pr":null,"issue":"OPEN","conflict":true,"broken":"","posts":[],"did":{},"killed":[]}');
        self::assertSame(0, $this->app(['project:add', 'Shop', 'example/shop', $this->folder.'/shop', 'someone'])->getExitCode());
        foreach (['build', 'review'] as $step) {
            self::assertSame(0, $this->app(['step:agent', '1', $step, 'codex', 'some-model'])->getExitCode());
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->folder);
    }

    public function testWithoutAnyRestart(): void
    {
        self::assertSame(0, $this->finish(false));
        self::assertSame(self::ONCE, $this->did());
    }

    public function testKilledAroundEveryAction(): void
    {
        self::assertGreaterThan(40, $this->finish(true));

        $did = $this->did();
        self::assertSame(7, $did['submit_again'], 'All 5 jobs lost their result, and so did the first request to submit again in each of the 2 threads.');
        unset($did['submit_again']);
        self::assertSame(self::ONCE, $did, 'Nothing happened twice.');
    }

    /**
     * Runs the ticket until it is merged, and returns how often the app was killed on the way.
     */
    private function finish(bool $kill): int
    {
        $kills = 0;
        for ($run = 0; $run < 200; ++$run) {
            $process = $this->app(['ticket:run', '1', '289', '--merge'], $kill);
            if ($process->hasBeenSignaled()) {
                ++$kills;
                continue;
            }
            self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
            if (str_contains($process->getOutput(), '#289 is done.')) {
                return $kills;
            }
        }
        self::fail('It never finished.');
    }

    /**
     * @return array<string, int>
     */
    private function did(): array
    {
        $world = json_decode((string) file_get_contents($this->folder.'/world.json'), true);
        self::assertIsArray($world);
        self::assertIsArray($world['did']);
        $did = [];
        foreach ($world['did'] as $what => $times) {
            self::assertIsInt($times);
            $did[(string) $what] = $times;
        }
        ksort($did);

        return $did;
    }

    /**
     * @param list<string> $arguments
     */
    private function app(array $arguments, bool $kill = false): Process
    {
        $process = new Process([\PHP_BINARY, __DIR__.'/../../bin/console', ...$arguments], env: [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '1',
            'TICKET_RUNNER_DATA' => $this->folder.'/data',
            'T3_COMMAND' => __DIR__.'/../Fake/World/t3',
            'GH_COMMAND' => __DIR__.'/../Fake/World/gh',
            'FAKE_WORLD' => $this->folder,
            'FAKE_WORLD_KILL' => $kill ? '1' : false,
        ]);
        try {
            $process->run();
        } catch (ProcessSignaledException) {
            // That is what the test is for.
        }

        return $process;
    }

    private function shell(string $command): void
    {
        Process::fromShellCommandline($command, $this->folder)->mustRun();
    }
}
