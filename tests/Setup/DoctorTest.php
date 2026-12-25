<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use App\GitHub\GitHub;
use App\Setup\Doctor;
use App\Setup\Problem;
use App\Setup\Readiness;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\ReadyStore;
use App\T3\T3;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The errors are copied from t3 0.1.17 and gh 2.108.0.
 */
final class DoctorTest extends TestCase
{
    private const string NOT_RUNNING = 'No running T3 Code server uses /x. Start T3 Code, then retry.';

    private string $folder;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->clock = new MockClock();
        $_ENV['FAKE_GH'] = $this->folder.'/gh';
    }

    protected function tearDown(): void
    {
        unset($_ENV['FAKE_GH'], $_ENV['FAKE_GH_VERSION'], $_ENV['FAKE_T3_READY']);
        (new Filesystem())->remove($this->folder);
    }

    public function testNothingIsWrong(): void
    {
        self::assertEquals(new Readiness(accounts: ['home', 'work', 'someone']), $this->doctor()->look());
    }

    /**
     * @return iterable<string, array{array<string, string>, list<mixed>, string, string}>
     */
    public static function problems(): iterable
    {
        yield 'T3 is not running' => [['FAKE_T3_READY' => self::NOT_RUNNING], [], 'not running', 't3 serve'];
        yield 'T3 is too old' => [['FAKE_T3_READY' => "ERROR\n  Unknown subcommand \"list\" for \"t3 thread\""], [], 'too old', 't3 update'];
        yield 'T3 has another problem' => [['FAKE_T3_READY' => 'The database is locked.'], [], 'The database is locked.', 't3 doctor'];
        yield 'gh is too old' => [['FAKE_GH_VERSION' => '2.93.1'], [], 'This is 2.93.1, and at least 2.94.0', 'brew upgrade gh'];
        yield 'gh is signed out' => [[], [['out' => ['hosts' => new \stdClass()]]], 'not signed in', 'gh auth login'];
        yield 'a sign-in does not work any more' => [[], [self::account('non-200 OK status code: 401 Unauthorized body: "..."')], 'not signed in', 'gh auth login'];
        yield 'GitHub is away' => [[], [self::account('Get "https://api.github.com/": dial tcp: connection refused')], 'GitHub cannot be reached.', 'gh auth status'];
    }

    /**
     * @param array<string, string> $environment
     * @param list<mixed>           $replies
     */
    #[DataProvider('problems')]
    public function testEachProblemHasItsOwnMessageAndCommand(array $environment, array $replies, string $text, string $command): void
    {
        $_ENV = array_merge($_ENV, $environment);
        file_put_contents($this->folder.'/gh', json_encode($replies, \JSON_THROW_ON_ERROR));
        $problems = $this->doctor()->look()->problems;
        self::assertCount(1, $problems);
        self::assertStringContainsString($text, $problems[0]->text);
        self::assertSame($command, $problems[0]->command);
    }

    public function testMissingCommands(): void
    {
        $doctor = new Doctor(new T3('no-such-t3'), new GitHub('no-such-gh', $this->clock), $this->store(), $this->clock);
        self::assertSame(['npm install --global t3', 'brew install gh'], array_map(static fn (Problem $problem): string => $problem->command, $doctor->look()->problems));
    }

    public function testAnUntestedT3IsOnlyAWarning(): void
    {
        $_ENV['FAKE_T3_READY'] = 'v9.0.0-beta.1';
        $found = $this->doctor()->look();
        self::assertSame([], $found->problems);
        self::assertStringContainsString('not been tested with T3 Code 9.0.0-beta.1, only with 0.1.17', $found->warnings[0]);
    }

    public function testItLooksAgainSoonerWhileSomethingIsWrong(): void
    {
        $_ENV['FAKE_T3_READY'] = self::NOT_RUNNING;
        self::assertCount(1, $this->doctor()->look()->problems);
        unset($_ENV['FAKE_T3_READY']);
        $this->clock->sleep(5);
        self::assertCount(1, $this->doctor()->look()->problems, 'It remembers.');
        $this->clock->sleep(5);
        self::assertCount(0, $this->doctor()->look()->problems);

        $_ENV['FAKE_T3_READY'] = self::NOT_RUNNING;
        $this->clock->sleep(59);
        self::assertCount(0, $this->doctor()->look()->problems);
        $this->clock->sleep(1);
        self::assertCount(1, $this->doctor()->look()->problems);
    }

    /**
     * @return array<string, mixed>
     */
    private static function account(string $error): array
    {
        return ['out' => ['hosts' => ['github.com' => [['login' => 'home', 'state' => 'error', 'error' => $error, 'active' => true]]]]];
    }

    private function doctor(): Doctor
    {
        return new Doctor(new T3(__DIR__.'/../Fake/t3'), new GitHub(__DIR__.'/../Fake/gh', $this->clock), $this->store(), $this->clock);
    }

    private function store(): ReadyStore
    {
        return new ReadyStore(new Database(new DataFolder($this->folder.'/data'), __DIR__.'/../../migrations'));
    }
}
