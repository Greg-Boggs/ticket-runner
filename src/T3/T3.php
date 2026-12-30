<?php

declare(strict_types=1);

namespace App\T3;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The only class that runs the t3 command.
 *
 * It reports what happened and decides nothing. See docs/stage-1-findings.md for how t3 behaves.
 */
final readonly class T3
{
    /** The versions this app was tried with. The replies in the tests are copied from them. */
    public const array TESTED = ['0.1.17'];

    private const int SHORT_CALL_SECONDS = 60;

    /** How many questions about models to ask at the same time. */
    private const int AT_ONCE = 10;

    /**
     * How t3 words a request that it turned down before it started anything.
     */
    private const string REFUSALS = '/No thread was created|is not advertised by provider|rejected options|is disabled for project|No T3 Code project matches|No running T3 Code server|Couldn.t recreate the missing workspace of thread .*?, so the message was not sent\./s';

    public function __construct(
        #[Autowire('%env(T3_COMMAND)%')]
        private string $command,
    ) {
    }

    /**
     * Starts an agent in a new worktree and waits for it to finish.
     *
     * T3 refuses a branch that already exists, so the same branch name can never start two agents.
     *
     * @param array<string, mixed> $schema JSON Schema of the result
     */
    public function start(string $project, string $title, string $prompt, AgentChoice $agent, string $base, string $branch, array $schema, int $timeLimit): Outcome
    {
        return $this->ask(
            ['start', $project, '-', '--title', $title, '--worktree', $base, '--branch', $branch, ...$agent->arguments()],
            $prompt,
            $schema,
            $timeLimit,
        );
    }

    /**
     * Sends a message to an existing thread and waits. If the thread is waiting on a question, this answers it.
     *
     * @param array<string, mixed> $schema JSON Schema of the result
     */
    public function send(string $threadId, string $prompt, array $schema, int $timeLimit): Outcome
    {
        $outcome = $this->ask(['send', $threadId, '-'], $prompt, $schema, $timeLimit);

        return new Outcome($outcome->kind, $outcome->threadId ?? $threadId, $outcome->result, $outcome->message);
    }

    /**
     * Sets who answers the next message in a thread.
     */
    public function configure(string $threadId, AgentChoice $agent): void
    {
        $this->read(['configure', $threadId, ...$agent->arguments()]);
    }

    public function show(string $threadId): Thread
    {
        $data = $this->read(['show', $threadId, '--messages', '1']);
        $thread = $data['thread'] ?? null;
        if (!\is_array($thread)) {
            throw new T3Exception('T3 described a thread in a way this app does not understand.');
        }

        return new Thread(
            id: self::text($thread, 'threadId') ?? throw new T3Exception('T3 returned a thread without an id.'),
            title: self::text($thread, 'title') ?? '',
            status: ThreadStatus::tryFrom(self::text($thread, 'status') ?? '') ?? throw new T3Exception(\sprintf('T3 returned an unknown thread status "%s".', self::text($thread, 'status') ?? '')),
            // A thread with an open question still says "running".
            hasQuestion: 0 < (\is_int($thread['pendingRequestCount'] ?? null) ? $thread['pendingRequestCount'] : 0),
            runs: \is_int($thread['runCount'] ?? null) ? $thread['runCount'] : 0,
            branch: self::text($thread, 'branch'),
            worktree: self::text($thread, 'worktreePath'),
            permissionMode: self::text($thread, 'runtimeMode') ?? '',
            link: self::text($thread, 'link') ?? '',
            error: self::text($data, 'error') ?? '',
            updatedAt: self::time($thread, 'updatedAt'),
            snoozedUntil: self::time($thread, 'snoozedUntil'),
        );
    }

    /**
     * @param array<mixed> $row
     */
    private static function time(array $row, string $name): ?\DateTimeImmutable
    {
        return date_create_immutable(self::text($row, $name) ?? '-') ?: null;
    }

    /**
     * T3 cannot list its projects, but it does say when a folder is not in one.
     */
    public function hasProject(string $folder): bool
    {
        try {
            $this->read(['list', '--project', $folder]);
        } catch (T3Exception $e) {
            return str_contains($e->getMessage(), 'No T3 Code project matches') ? false : throw $e;
        }

        return true;
    }

    /**
     * T3's own number for a project. The app can only see it on a thread, so a project without threads has none here.
     */
    public function projectId(string $folder): ?string
    {
        $first = $this->read(['list', '--project', $folder])[0] ?? null;

        return \is_array($first) ? self::text($first, 'projectId') : null;
    }

    /**
     * Null means that there is no such command.
     */
    public function version(): ?string
    {
        $process = new Process([$this->command, '--version'], timeout: self::SHORT_CALL_SECONDS);
        try {
            $process->run();
        } catch (ProcessException $e) {
            throw new T3Exception($e->getMessage(), previous: $e);
        }
        if (127 === $process->getExitCode() && !is_file($this->command) && null === new ExecutableFinder()->find($this->command)) {
            return null;
        }
        if (!$process->isSuccessful() || 1 !== preg_match('/\d+\.\d+\.\d+\S*/', $process->getOutput(), $version)) {
            throw new T3Exception(trim($process->getErrorOutput()) ?: 'The t3 command does not say its version.');
        }

        return $version[0];
    }

    /**
     * Whether a T3 server can be asked. It does not matter which project it is asked about.
     */
    public function isRunning(): bool
    {
        try {
            $this->hasProject('/');
        } catch (T3Exception $e) {
            return str_contains($e->getMessage(), 'No running T3 Code server') ? false : throw $e;
        }

        return true;
    }

    /**
     * Asks T3 about agents and models, without starting anything.
     *
     * No command does this. But T3 checks the agent, the model and the options before it looks at the base branch, so a
     * start with impossible efforts gets the possible ones as its answer. If T3 does not know the agent, it skips those
     * checks and only complains about the branch.
     *
     * @param list<array{string, string}> $questions agent and model
     *
     * @return list<ModelAnswer> in the same order
     */
    public function describe(string $project, array $questions): array
    {
        $answers = [];
        foreach (array_chunk($questions, self::AT_ONCE) as $chunk) {
            $running = [];
            foreach ($chunk as [$agent, $model]) {
                $process = $this->process([
                    'start', $project, 'Nothing', '--worktree', 'ticket-runner/no-such-branch', '--branch', 'ticket-runner/never',
                    '--provider', $agent, '--model', $model, '--option', 'effort=?', '--option', 'reasoningEffort=?',
                ], self::SHORT_CALL_SECONDS);
                $process->start();
                $running[] = [$process, $agent, $model];
            }
            foreach ($running as [$process, $agent, $model]) {
                try {
                    $process->wait();
                } catch (ProcessException $e) {
                    throw new T3Exception($e->getMessage(), previous: $e);
                }
                $answers[] = self::answer(trim($process->getErrorOutput()), $agent, $model);
            }
        }

        return $answers;
    }

    private static function answer(string $said, string $agent, string $model): ModelAnswer
    {
        $name = AgentChoice::name($agent);
        if (str_contains($said, 'rejected options')) {
            $found = preg_match('/Option (effort|reasoningEffort) must be one of: ([^.]+)/', $said, $match);

            return 1 === $found ? new ModelAnswer(true, null, $match[1], explode(', ', trim($match[2]))) : new ModelAnswer(true);
        }

        return match (true) {
            str_contains($said, 'is not advertised by provider') => new ModelAnswer(true, \sprintf('T3 Code does not offer the model "%s" for %s.', $model, $name)),
            str_contains($said, 'is disabled for project') => new ModelAnswer(false, \sprintf('%s is turned off in T3 Code for this project.', $name)),
            str_contains($said, 'does not resolve to a commit') => new ModelAnswer(false, \sprintf('%s is not ready in T3 Code. Check that it is installed, turned on and signed in there.', $name)),
            default => throw new T3Exception('' === $said ? 'T3 returned nothing.' : $said),
        };
    }

    /**
     * Whether an agent is at work in a thread now. One that waits for an answer is not, and neither is one that was deleted.
     */
    public function isWorking(string $threadId): bool
    {
        try {
            $thread = $this->show($threadId);
        } catch (ThreadGone) {
            return false;
        }

        return $thread->status->isWorking() && !$thread->hasQuestion;
    }

    /**
     * Finds the thread that works on a branch, for when the app stopped before it could save the thread's id.
     *
     * The list has titles but no branches, so the title narrows it down first.
     */
    public function find(string $project, string $title, string $branch): ?Thread
    {
        foreach ($this->read(['list', '--project', $project]) as $row) {
            if (!\is_array($row) || self::text($row, 'title') !== $title || null === $id = self::text($row, 'threadId')) {
                continue;
            }
            $thread = $this->show($id);
            if ($thread->branch === $branch) {
                return $thread;
            }
        }

        return null;
    }

    /**
     * @param list<string>         $arguments
     * @param array<string, mixed> $schema
     */
    private function ask(array $arguments, string $prompt, array $schema, int $timeLimit): Outcome
    {
        $schemaFile = tempnam(sys_get_temp_dir(), 'ticket-runner-');
        if (false === $schemaFile) {
            throw new T3Exception('Cannot write a temporary file.');
        }
        try {
            file_put_contents($schemaFile, json_encode($schema, \JSON_THROW_ON_ERROR));
            $process = $this->process([...$arguments, '--output-schema', $schemaFile, '--wait'], $timeLimit);
            $process->setInput($prompt);
            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                return new Outcome(OutcomeKind::TimedOut, message: \sprintf('The agent did not finish within %d seconds.', $timeLimit));
            }

            return $this->outcome($process, $schema);
        } catch (ProcessException $e) {
            // The program could not be run, or was killed. Nobody knows how far it got.
            return new Outcome(OutcomeKind::Unknown, message: $e->getMessage());
        } finally {
            unlink($schemaFile);
        }
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function outcome(Process $process, array $schema): Outcome
    {
        $errors = trim($process->getErrorOutput());
        $data = json_decode($process->getOutput(), true);
        if (!\is_array($data)) {
            $refused = 1 === $process->getExitCode() && 1 === preg_match(self::REFUSALS, $errors);

            return new Outcome($refused ? OutcomeKind::Refused : OutcomeKind::Unknown, message: '' === $errors ? 'T3 returned nothing.' : $errors);
        }

        $thread = self::text($data, 'threadId');
        $message = self::text($data, 'error') ?? self::text($data, 'reply') ?? $errors;
        $result = self::result($data['output'] ?? null, $schema);

        return match ([$process->getExitCode(), $data['status'] ?? null]) {
            [0, 'completed'] => null === $result
                ? new Outcome(OutcomeKind::BadResult, $thread, message: $message)
                : new Outcome(OutcomeKind::Completed, $thread, $result, $message),
            [2, 'waiting'] => new Outcome(OutcomeKind::AskedQuestion, $thread, message: $message),
            [1, 'failed'] => new Outcome(null === UsageLimit::in($message, new \DateTimeImmutable()) ? OutcomeKind::Failed : OutcomeKind::UsageLimit, $thread, message: $message),
            default => new Outcome(OutcomeKind::Unknown, $thread, message: $message),
        };
    }

    /**
     * T3 checks the result against the schema. This only makes sure that one arrived with every required field.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>|null
     */
    private static function result(mixed $output, array $schema): ?array
    {
        if (!\is_array($output)) {
            return null;
        }
        $result = [];
        foreach ($output as $name => $value) {
            $result[(string) $name] = $value;
        }
        foreach (\is_array($schema['required'] ?? null) ? $schema['required'] : [] as $name) {
            if (!\is_string($name) || !\array_key_exists($name, $result)) {
                return null;
            }
        }

        return $result;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<mixed>
     */
    private function read(array $arguments): array
    {
        $process = $this->process($arguments, self::SHORT_CALL_SECONDS);
        try {
            $process->run();
        } catch (ProcessException $e) {
            throw new T3Exception($e->getMessage(), previous: $e);
        }
        $data = json_decode($process->getOutput(), true);
        if (!$process->isSuccessful() || !\is_array($data)) {
            $error = trim($process->getErrorOutput()) ?: 'T3 returned something this app does not understand.';
            throw str_contains($error, 'is no longer available') ? new ThreadGone($error) : new T3Exception($error);
        }

        return $data;
    }

    /**
     * @param list<string> $arguments
     */
    private function process(array $arguments, int $timeLimit): Process
    {
        return new Process([$this->command, 'thread', ...$arguments, '--json'], timeout: $timeLimit);
    }

    /**
     * @param array<mixed> $data
     */
    private static function text(array $data, string $name): ?string
    {
        $value = $data[$name] ?? null;

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
