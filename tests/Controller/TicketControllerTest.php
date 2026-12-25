<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Runner\Finding;
use App\Runner\Happening;
use App\Runner\RunnerLock;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\FindingStore;
use App\Storage\GoStore;
use App\Storage\JobStore;
use App\Storage\ProjectStore;
use App\Storage\TicketStore;
use App\Ticket\StuckReason;
use App\Ticket\TicketEvent;
use App\Ticket\TicketProgress;
use App\Ticket\TicketState;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class TicketControllerTest extends WebTestCase
{
    private const string BAD = '<script>alert("x")</script>';

    private string $folder;
    private KernelBrowser $client;
    private Database $database;
    private MockClock $clock;
    private int $ticket;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $_ENV['TICKET_RUNNER_DATA'] = $_SERVER['TICKET_RUNNER_DATA'] = $this->folder.'/data';
        $_ENV['T3_COMMAND'] = $_SERVER['T3_COMMAND'] = __DIR__.'/../Fake/t3';
        $_ENV['FAKE_T3'] = $this->folder.'/t3';
        $_ENV['GH_COMMAND'] = $_SERVER['GH_COMMAND'] = __DIR__.'/../Fake/gh';
        $_ENV['FAKE_GH'] = $this->folder.'/gh';
        $_ENV['FAKE_GH_ACCOUNTS'] = '{"someone":"token"}';
        $this->client = self::createClient(server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->clock = new MockClock('2027-01-01');
        $this->database = new Database(new DataFolder($this->folder.'/data'), __DIR__.'/../../migrations');
        $projects = new ProjectStore($this->database, $this->clock);
        $this->ticket = $projects->addTicket($projects->add('Shop', 'example/shop', '/shop', 'someone'), 289, 'Fix '.self::BAD, null);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_ENV['TICKET_RUNNER_DATA'], $_SERVER['TICKET_RUNNER_DATA'], $_ENV['T3_COMMAND'], $_SERVER['T3_COMMAND'], $_ENV['FAKE_T3'], $_ENV['GH_COMMAND'], $_SERVER['GH_COMMAND'], $_ENV['FAKE_GH'], $_ENV['FAKE_GH_ACCOUNTS']);
        (new Filesystem())->remove($this->folder);
    }

    public function testATicketThatHasNotStarted(): void
    {
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('main', '0 of 1 tickets done');

        $this->client->request('GET', '/projects/1/tickets/289');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.state', 'Waiting');
        self::assertSelectorNotExists('main .notice:not([hidden])');
    }

    public function testEachJobShowsWhoDidItAndWhatCameOfIt(): void
    {
        $this->advance(TicketEvent::Started, TicketState::Building);
        $jobs = new JobStore($this->database, $this->clock);
        $jobs->finish($jobs->start($this->ticket, 'build', 1, 'Do '.self::BAD, 'codex', 'some-model', 'high'), 'completed', ['pr' => 351, 'summary' => 'Did '.self::BAD, 'undone' => 'The docs.']);
        $this->advance(TicketEvent::PrOpened, TicketState::Reviewing, detail: self::BAD, pr: 351);
        $jobs->start($this->ticket, 'review', 2, 'Review it.', 'claudeAgent', 'other-model', null);
        (new FindingStore($this->database))->save($this->ticket, [new Finding(1, 'high', self::BAD, self::BAD, false, self::BAD)]);

        $page = $this->client->request('GET', '/projects/1/tickets/289');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $page->filter('.job')->selectLink('PR #351'));
        self::assertSelectorTextSame('h1', '#289 Fix '.self::BAD);
        self::assertSame('https://github.com/example/shop/pull/351', $page->selectLink('PR #351')->link()->getUri());
        self::assertCount(1, $page->selectLink('Open chat of review, try 2'));
        self::assertCount(0, $page->selectLink('Open chat of build, try 1'), 'It ended without a thread.');
        [$review, $build] = [$page->filter('.job')->eq(0)->text(), $page->filter('.job')->eq(1)->text()];
        self::assertStringContainsString('Review, try 2 claudeAgent, other-model.', $review);
        self::assertStringContainsString('codex, some-model, high effort.', $build);
        self::assertStringContainsString('Completed Did '.self::BAD, $build);
        self::assertStringContainsString('Not done: The docs.', $build);
        self::assertStringNotContainsString('<script>alert', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $page->filter('script'));
        self::assertStringContainsString("script-src 'self'", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));

        $this->client->request('GET', '/');
        self::assertSelectorExists('a[href="/projects/1/tickets/289"]');
    }

    public function testItSaysWhenTheRunnerIsStopped(): void
    {
        $this->advance(TicketEvent::Started, TicketState::Building);
        (new JobStore($this->database, $this->clock))->start($this->ticket, 'build', 1, 'Do it.', 'codex', 'some-model', null);
        $this->client->request('GET', '/projects/1/tickets/289/now');
        self::assertSelectorTextContains('.notice', 'the queue is stopped');
        self::assertSelectorTextContains('.job', 'Not finished');

        $lock = new RunnerLock(new DataFolder($this->folder.'/data'));
        $lock->acquire();
        new GoStore($this->database)->busy(1, true);
        $this->client->request('GET', '/projects/1/tickets/289/now');
        self::assertSelectorNotExists('.notice');
        self::assertSelectorTextContains('.job', 'Working');
        $lock->release();
    }

    public function testAStuckTicketSaysWhy(): void
    {
        $this->advance(TicketEvent::Started, TicketState::Stuck, 'It asked: which one?', reason: StuckReason::AgentAskedQuestion);
        $this->client->request('GET', '/projects/1/tickets/289');
        self::assertSelectorTextSame('.state', 'Stuck: agent asked question');
        self::assertSelectorTextContains('.state + .text', 'which one?');
    }

    public function testYouDecideAboutAStuckTicket(): void
    {
        $stuck = fn () => $this->advance(TicketEvent::Started, TicketState::Stuck, 'It asked: which one?', reason: StuckReason::AgentAskedQuestion);
        $stuck();
        $this->database->run('UPDATE ticket SET labelled = 1');
        file_put_contents($this->folder.'/gh', json_encode([['exit' => 1, 'err' => 'gh: Label does not exist (HTTP 404)']]));

        $this->client->request('GET', '/projects/1/tickets/289');
        $this->client->submitForm('Try again', ['note' => ' The blue one. ']);
        self::assertResponseRedirects('/projects/1/tickets/289', 303);
        self::assertSame([['state' => 'building', 'labelled' => 0]], $this->database->select('SELECT state, labelled FROM ticket'));
        self::assertSame('The blue one.', new TicketStore($this->database, $this->clock)->get($this->ticket)->note);

        $this->client->request('POST', '/projects/1/tickets/289/decide', ['choice' => 'skip']);
        self::assertResponseRedirects();
        self::assertSame([['state' => 'building']], $this->database->select('SELECT state FROM ticket'), 'It is not stuck any more, so a page that is out of date changes nothing.');

        $this->database->run("UPDATE ticket SET state = 'waiting'");
        $stuck();
        file_put_contents($this->folder.'/gh', json_encode([['exit' => 1, 'err' => 'No connection.']]));
        $this->client->request('POST', '/projects/1/tickets/289/decide', ['choice' => 'done']);
        self::assertSelectorTextContains('main', 'Nothing has changed No connection.');
        file_put_contents($this->folder.'/gh', json_encode([['out' => '']]));
        $this->client->request('POST', '/projects/1/tickets/289/decide', ['choice' => 'done']);
        self::assertStringContainsString('"issue","close","289"', (string) file_get_contents($this->folder.'/gh.calls'));
        self::assertSame([['state' => 'done']], $this->database->select('SELECT state FROM ticket'));
    }

    public function testNoRetryWhileTheAgentIsStillWorking(): void
    {
        $this->advance(TicketEvent::Started, TicketState::Stuck, reason: StuckReason::AgentTimedOut);
        $jobs = new JobStore($this->database, $this->clock);
        $job = $jobs->start($this->ticket, 'build', 1, 'Do it.', 'codex', 'some-model', null);
        $jobs->useThread($job, 'mcp:1');
        $jobs->finish($job, 'timed_out', null);
        file_put_contents($this->folder.'/t3', json_encode([['out' => ['thread' => ['threadId' => 'mcp:1', 'title' => '', 'status' => 'running']]]]));
        $this->client->request('POST', '/projects/1/tickets/289/decide', ['choice' => 'retry']);
        self::assertSelectorTextContains('main', 'The agent is still working on #289.');
        self::assertSame([['state' => 'stuck']], $this->database->select('SELECT state FROM ticket'));
    }

    public function testAUsageLimitIsShown(): void
    {
        $this->advance(TicketEvent::Started, TicketState::Building);
        $jobs = new JobStore($this->database, $this->clock);
        $jobs->pause($jobs->start($this->ticket, 'build', 1, 'Do it.', 'codex', 'some-model', null), 1, $this->clock->now(), new \DateTimeImmutable('2027-01-01T03:00:00Z'));
        $this->client->request('GET', '/projects/1/tickets/289');
        self::assertSelectorTextContains('.job strong', 'Waiting for a usage limit until');
        self::assertSelectorExists('.job time[datetime="2027-01-01T03:00:00+00:00"]');
    }

    public function testTheHistoryOfAFinishedTicketStays(): void
    {
        $this->advance(TicketEvent::Started, TicketState::Building);
        $jobs = new JobStore($this->database, $this->clock);
        $build = $jobs->start($this->ticket, 'build', 1, "Do it.\n\nAll of it.", 'codex', 'some-model', 'high');
        $this->clock->sleep(60);
        $jobs->pause($build, 1, $this->clock->now(), null);
        $this->clock->sleep(2 * 3600);
        $jobs->unpause($build, 2 * 3600);
        $this->clock->sleep(3600 + 4 * 60);
        $jobs->finish($build, 'completed', ['pr' => 351, 'summary' => 'Did it.', 'undone' => '']);
        $this->advance(TicketEvent::PrOpened, TicketState::Reviewing, pr: 351);
        $review = $jobs->start($this->ticket, 'review', 1, 'Review it.', 'claudeAgent', 'other-model', null);
        $this->clock->sleep(42);
        $jobs->finish($review, 'completed', ['findings' => [['severity' => 'high', 'file' => 'a.php', 'problem' => 'It is “wrong”.']]]);
        $limited = $jobs->start($this->ticket, 'review', 2, 'Review it.', 'claudeAgent', 'other-model', null);
        $jobs->pause($limited, 1, $this->clock->now(), null);
        $this->clock->sleep(600);
        $jobs->finish($limited, 'usage_limit', ['message' => 'It has not carried on.']);
        $this->advance(TicketEvent::Merged, TicketState::Done);

        // Nothing but the app's own data is there: no project folder, no worktree, no T3 and no GitHub.
        self::ensureKernelShutdown();
        $page = $this->client->request('GET', '/projects/1/tickets/289');

        $job = static fn (int $at): string => $page->filter('.job')->eq($at)->text();
        self::assertStringContainsString('Took 0 s, and waited 10 min for a usage limit', $job(0));
        self::assertStringContainsString('Usage limit It has not carried on.', $job(0));
        self::assertStringContainsString('Took 42 s', $job(1));
        self::assertStringContainsString('Found 1 problem.', $job(1));
        self::assertStringContainsString('It is “wrong”.', $page->filter('#answer-'.$review)->text());
        self::assertStringContainsString('Build, try 1 codex, some-model, high effort.', $job(2));
        self::assertStringContainsString('Took 1 h 5 min, and waited 2 h 0 min for a usage limit', $job(2));
        self::assertSame("Do it.\n\nAll of it.", $page->filter('#prompt-'.$build.' pre')->text(normalizeWhitespace: false));
    }

    public function testTheChatOpensWhileTheAgentIsStillWorking(): void
    {
        $this->advance(TicketEvent::Started, TicketState::Building);
        $job = (new JobStore($this->database, $this->clock))->start($this->ticket, 'build', 1, 'Do it.', 'codex', 'some-model', null);
        $title = \sprintf('#289 Fix %s (build, job %d)', self::BAD, $job);
        file_put_contents($this->folder.'/t3', json_encode([
            ['out' => [['threadId' => 'mcp:1', 'title' => $title]]],
            ['out' => ['thread' => ['threadId' => 'mcp:1', 'title' => $title, 'status' => 'running', 'branch' => 'ticket/289', 'link' => 'https://t3.example/threads/1']]],
            ['exit' => 1, 'err' => 'No running T3 Code server uses /x.'],
        ]));

        $this->client->request('GET', '/projects/1/tickets/289/jobs/'.$job.'/thread');
        self::assertResponseRedirects('https://t3.example/threads/1');

        $this->client->request('GET', '/projects/1/tickets/289/jobs/'.$job.'/thread');
        self::assertResponseStatusCodeSame(502);
        self::assertSelectorTextContains('main', 'No running T3 Code server');
    }

    public function testUnknownTicketsAndOtherHostNamesAreRefused(): void
    {
        $this->client->request('GET', '/projects/1/tickets/1');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/projects/1/tickets/289', server: ['HTTP_HOST' => 'evil.example']);
        self::assertResponseStatusCodeSame(400);
    }

    private function advance(TicketEvent $event, TicketState $state, string $detail = '', ?int $pr = null, ?StuckReason $reason = null): void
    {
        $tickets = new TicketStore($this->database, $this->clock);
        $tickets->advance($tickets->get($this->ticket), new TicketProgress($state, stuckReason: $reason, stuckIn: null === $reason ? null : TicketState::Building), new Happening($event, $detail, $pr));
    }
}
