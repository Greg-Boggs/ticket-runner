<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Go\StopAt;
use App\Runner\Finding;
use App\Runner\Happening;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\FindingStore;
use App\Storage\GoStore;
use App\Storage\JobStore;
use App\Storage\ProjectStore;
use App\Storage\ReviewStore;
use App\Storage\TicketStore;
use App\Ticket\StuckReason;
use App\Ticket\TicketEvent;
use App\Ticket\TicketProgress;
use App\Ticket\TicketState;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;

final class ReviewControllerTest extends WebTestCase
{
    private const string BAD = '<script>alert("x")</script>';
    private const string COMMIT = 'abcdef1234abcdef1234abcdef1234abcdef1234';

    private string $folder;
    private KernelBrowser $client;
    private Database $database;
    private ReviewStore $reviews;

    /** @var array<int, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $_ENV['TICKET_RUNNER_DATA'] = $_SERVER['TICKET_RUNNER_DATA'] = $this->folder.'/data';
        $_ENV['T3_COMMAND'] = $_SERVER['T3_COMMAND'] = __DIR__.'/../Fake/t3';
        $_ENV['GH_COMMAND'] = $_SERVER['GH_COMMAND'] = __DIR__.'/../Fake/gh';
        $_ENV['FAKE_GH'] = $this->folder.'/gh';
        $_ENV['FAKE_GH_ACCOUNTS'] = '{"someone":"token"}';
        $this->client = self::createClient();
        $clock = new NativeClock();
        $this->database = new Database(new DataFolder($this->folder.'/data'), __DIR__.'/../../migrations');
        $projects = new ProjectStore($this->database, $clock);
        $this->reviews = new ReviewStore($this->database, $clock);
        $project = $projects->add('Shop', 'example/shop', '/shop', 'someone');
        foreach ([1 => 10, 2 => 10, 3 => 10, 4 => 20] as $number => $epic) {
            $this->ids[$number] = $projects->addTicket($project, $number, 'Ticket '.$number, $epic);
        }
        $this->database->run("INSERT INTO epic (project_id, number, title) VALUES (1, 10, 'Checkout'), (1, 20, 'Release')");
        $this->database->run("UPDATE ticket SET state = 'done', pr_number = 50 + number WHERE number IN (1, 4)");

        // #1 was built twice, and one of its findings was fixed.
        $jobs = new JobStore($this->database, $clock);
        foreach (['Old.', 'Payments are tried again. '.self::BAD] as $summary) {
            $jobs->finish($jobs->start($this->ids[1], 'build', 1, 'Do it.', 'codex', 'some-model', null), 'completed', ['pr' => 51, 'summary' => $summary, 'try' => 'Open /pay.', 'undone' => 'The docs.']);
        }
        new FindingStore($this->database)->save($this->ids[1], [new Finding(1, 'high', 'a.php', 'It breaks.', true, 'Fixed it.'), new Finding(2, 'low', 'b.php', 'It is slow.', false, 'It is '.self::BAD)]);
        new FindingStore($this->database)->save($this->ids[4], [new Finding(1, 'high', 'z.php', 'Other epic.', null)]);

        // #2 got stuck and was skipped. You did #3 yourself.
        $tickets = new TicketStore($this->database, $clock);
        $stuck = $tickets->advance($tickets->get($this->ids[2]), new TicketProgress(TicketState::Stuck, stuckReason: StuckReason::AgentAskedQuestion, stuckIn: TicketState::Building), new Happening(TicketEvent::AgentAskedQuestion, 'It needs a Mac.'));
        $tickets->advance($stuck, new TicketProgress(TicketState::Skipped), new Happening(TicketEvent::YouSkipped));
        $tickets->advance($tickets->get($this->ids[3]), new TicketProgress(TicketState::Done), new Happening(TicketEvent::YouFinishedByHand));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (['TICKET_RUNNER_DATA', 'T3_COMMAND', 'GH_COMMAND', 'FAKE_GH', 'FAKE_GH_ACCOUNTS'] as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
        (new Filesystem())->remove($this->folder);
    }

    public function testBeforeTheFirstStop(): void
    {
        $this->client->request('GET', '/projects/1/review');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Nothing to review yet');
        self::assertSelectorExists('#go');
        $this->client->request('GET', '/projects/1');
        self::assertSelectorNotExists('#to-review');
        $this->client->request('GET', '/projects/9/review');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAPullRequest(): void
    {
        $this->database->run("UPDATE ticket SET state = 'ready_for_you' WHERE number = 1");
        $this->reviews->save(1, StopAt::Pr, self::COMMIT, ticketId: $this->ids[1]);
        $this->checks('success');

        $page = $this->client->request('GET', '/projects/1/review');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'PR #51: Ticket 1');
        self::assertSelectorTextSame('#tests', 'Tests passed on commit abcdef1. Go merges this commit and nothing newer.');
        self::assertStringContainsString('commits/'.self::COMMIT.'/check-runs', str_replace('\/', '/', (string) file_get_contents($this->folder.'/gh.calls')));
        $text = $page->filter('[data-part=review]')->text();
        foreach (['Payments are tried again. '.self::BAD, 'Open /pay.', 'The docs.', 'gh pr checkout 51 --detach'] as $part) {
            self::assertStringContainsString($part, $text);
        }
        self::assertSelectorCount(1, '#declined > li');
        self::assertSelectorTextContains('#declined', 'Low, b.php: It is slow. Why not: It is '.self::BAD);
        self::assertSelectorNotExists('#skipped');
        self::assertSame('https://github.com/example/shop/pull/51/files', $page->selectLink('See what changed in PR #51')->link()->getUri());
        self::assertStringNotContainsString('<script>alert', (string) $this->client->getResponse()->getContent());

        // The fake would fail if it were asked again.
        $this->client->request('GET', '/projects/1/review/now');
        self::assertSelectorTextContains('#tests', 'Tests passed');
        $this->client->request('GET', '/projects/1');
        self::assertSelectorTextContains('.good', 'A PR is ready for your review.');

        new GoStore($this->database)->go(1, StopAt::Pr, null);
        $this->client->request('GET', '/projects/1/review/now');
        self::assertSelectorTextContains('.notice', 'You have pressed Go since.');
        self::assertSelectorTextSame('#tests', 'Tests passed on commit abcdef1.');
        $this->client->request('GET', '/projects/1');
        self::assertSelectorNotExists('#to-review');
    }

    public function testSendingChangesBack(): void
    {
        $this->database->run("UPDATE ticket SET state = 'ready_for_you' WHERE number = 1");
        $this->reviews->save(1, StopAt::Pr, self::COMMIT, ticketId: $this->ids[1]);
        $this->checks('success');
        $this->client->setServerParameter('HTTP_SEC_FETCH_SITE', 'same-origin');
        $page = $this->client->request('GET', '/projects/1/review');
        $token = (string) $page->filter('[name=token]')->attr('value');
        self::assertSelectorExists('#notes[form="go-form"]');

        // Go with notes sends them back too, in case the script did not run.
        $this->client->request('POST', '/projects/1/go', ['token' => $token, 'action' => 'go', 'until' => 'epic', 'notes' => 'Use '.self::BAD]);
        self::assertResponseRedirects('/projects/1/review?sent=1');
        self::assertSame([['state' => 'fixing_review']], $this->database->select('SELECT state FROM ticket WHERE number = 1'));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.good', 'Your changes were sent.');
        self::assertSelectorNotExists('#notes[form]');

        $this->client->request('POST', '/projects/1/go', ['token' => $token, 'action' => 'back', 'notes' => 'Again.']);
        self::assertResponseRedirects('/projects/1/review?moved=1');

        // The agent answers your notes.
        $jobs = new JobStore($this->database, new NativeClock());
        $jobs->finish($jobs->start($this->ids[1], 'fix_review', 1, 'Do it.', 'codex', 'some-model', null), 'completed', ['summary' => 'Made it blue.', 'try' => 'Open /blue.']);
        $this->client->request('GET', '/projects/1/review');
        self::assertSelectorTextSame('#answer', 'Made it blue.');
        self::assertSelectorTextContains('[data-part=review]', 'Open /blue.');
    }

    public function testAnEpic(): void
    {
        $this->reviews->save(1, StopAt::Epic, self::COMMIT, epic: 10);
        $this->checks('failure');

        $this->client->request('GET', '/projects/1/review');

        self::assertSelectorTextSame('h1', 'Epic 1 of 2: Checkout is complete');
        self::assertSelectorTextContains('[data-part=review]', '1 PR merged, 1 ticket skipped.');
        self::assertSelectorTextSame('#tests', 'Tests failed on the main branch at commit abcdef1.');
        self::assertSelectorTextSame('#skipped', '#2 Ticket 2 You skipped it when it was stuck. Agent asked question: It needs a Mac.');
        self::assertSelectorTextSame('#undone', '#1 Ticket 1 The docs.');
        self::assertSelectorCount(1, '#declined > li');
        self::assertSelectorTextContains('.rows', 'You finished this one yourself.');
        self::assertSelectorTextNotContains('main', 'Ticket 4');
    }

    public function testAProject(): void
    {
        $this->reviews->save(1, StopAt::Project, self::COMMIT);
        file_put_contents($this->folder.'/gh', json_encode([['exit' => 1, 'err' => 'HTTP 502']], \JSON_THROW_ON_ERROR));

        $this->client->request('GET', '/projects/1/review');

        self::assertSelectorTextSame('h1', 'Shop is complete');
        self::assertSelectorTextContains('#tests', 'GitHub has not said yet whether tests passed on the main branch');
        self::assertSelectorCount(2, 'details');
        self::assertSelectorTextContains('body', '2 epics, ');
        self::assertSelectorTextSame('#summary', 'There is no summary yet. Go has an agent write one.');
        $this->database->run('UPDATE project SET going = 1');
        $this->client->request('GET', '/projects/1/review/now');
        self::assertSelectorTextContains('.notice', 'An agent is still writing the summary.');
        self::assertSelectorNotExists('#summary');
        self::assertSelectorExists('#declined');
        $this->database->run('UPDATE project SET going = 0');
        $this->reviews->report(1, null, 'The agent failed.');
        $this->client->request('GET', '/projects/1/review/now');
        self::assertSelectorTextSame('#summary', 'The agent failed.');
        self::assertSelectorExists('#declined');
        $this->reviews->report(1, 'A <b>shop</b>.', null);
        $this->client->request('GET', '/projects/1/review/now');
        self::assertSelectorTextSame('#summary', 'A <b>shop</b>.');
        self::assertSelectorCount(2, '#declined > li');
        self::assertSelectorTextContains('#declined', 'The agent never answered this one.');

        // It asks again, but not every 2 seconds.
        $this->client->request('GET', '/projects/1/review/now');
        self::assertResponseIsSuccessful();
        $this->database->run("UPDATE review SET asked_at = '2020-01-01T00:00:00.000Z'");
        $this->checks(null);
        $this->client->request('GET', '/projects/1/review/now');
        self::assertSelectorTextContains('#tests', 'Tests are still running');
    }

    private function checks(?string $conclusion): void
    {
        file_put_contents($this->folder.'/gh', json_encode([
            ['out' => [['check_runs' => [['id' => 1, 'name' => 'test', 'status' => null === $conclusion ? 'in_progress' : 'completed', 'conclusion' => $conclusion, 'html_url' => 'https://run', 'app' => ['slug' => 'ci']]]]]],
            ['out' => [['statuses' => []]]],
        ], \JSON_THROW_ON_ERROR));
    }
}
