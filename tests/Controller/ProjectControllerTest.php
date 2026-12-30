<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Go\StopAt;
use App\Runner\AgentStep;
use App\Runner\Happening;
use App\Runner\RunnerLock;
use App\Runner\StepSetting;
use App\Setup\Template;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\GoStore;
use App\Storage\JobStore;
use App\Storage\ProjectStore;
use App\Storage\StepSettingStore;
use App\Storage\TicketStore;
use App\T3\AgentChoice;
use App\Ticket\StuckReason;
use App\Ticket\TicketEvent;
use App\Ticket\TicketProgress;
use App\Ticket\TicketState;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class ProjectControllerTest extends WebTestCase
{
    private const array ACCOUNTS = ['out' => ['hosts' => ['github.com' => [
        ['login' => 'work', 'state' => 'success', 'active' => false],
        ['login' => 'expired', 'state' => 'error', 'active' => false],
        ['login' => 'home', 'state' => 'success', 'active' => true],
    ]]]];
    private const array WRITE = ['out' => ['nameWithOwner' => 'example/shop', 'viewerPermission' => 'WRITE']];
    private const array READ = ['out' => ['nameWithOwner' => 'example/shop', 'viewerPermission' => 'READ']];
    private const array IN_T3 = ['out' => []];
    private const array NOT_IN_T3 = ['exit' => 1, 'err' => "No T3 Code project matches '/x'. Pass a project id or a path inside a project."];

    private string $folder;
    private KernelBrowser $client;
    private Database $database;
    private ProjectStore $projects;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        mkdir($this->folder.'/shop', recursive: true);
        new Process(['git', 'init', '-q'], $this->folder.'/shop')->mustRun();
        new Process(['git', 'remote', 'add', 'origin', 'git@github.com:Example/shop.git'], $this->folder.'/shop')->mustRun();
        $_ENV['TICKET_RUNNER_DATA'] = $_SERVER['TICKET_RUNNER_DATA'] = $this->folder.'/data';
        $_ENV['T3_COMMAND'] = $_SERVER['T3_COMMAND'] = __DIR__.'/../Fake/t3';
        $_ENV['GH_COMMAND'] = $_SERVER['GH_COMMAND'] = __DIR__.'/../Fake/gh';
        $_ENV['FAKE_T3'] = $this->folder.'/t3';
        $_ENV['FAKE_GH'] = $this->folder.'/gh';
        $_ENV['FAKE_GH_ACCOUNTS'] = '{"home":"token","work":"token"}';
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_SEC_FETCH_SITE', 'same-origin');
        $this->database = new Database(new DataFolder($this->folder.'/data'), __DIR__.'/../../migrations');
        $this->projects = new ProjectStore($this->database, new MockClock());
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (['TICKET_RUNNER_DATA', 'T3_COMMAND', 'GH_COMMAND', 'FAKE_T3', 'FAKE_GH', 'FAKE_GH_ACCOUNTS'] as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
        (new Filesystem())->remove($this->folder);
    }

    public function testAddingAProject(): void
    {
        $this->fake('gh', self::ACCOUNTS, self::WRITE);
        $this->fake('t3', self::IN_T3);

        $page = $this->client->request('GET', '/projects/new');
        self::assertSame(['home', 'work'], $page->filter('option')->each(static fn ($option): string => $option->text()));

        $this->client->submitForm('Add project', ['name' => 'Shop', 'account' => 'work', 'repository' => 'https://github.com/example/shop/', 'folder' => $this->folder.'/shop']);
        self::assertResponseRedirects('/projects/1/plan', 303);
        self::assertSame(StopAt::Pr, new GoStore($this->database)->get(1)->stopAt);
        $project = $this->projects->find(1);
        self::assertNotNull($project);
        self::assertSame(['Shop', 'example/shop', 'work', $this->folder.'/shop'], [$project->name, $project->repository->name, $project->repository->account, $project->folder]);
    }

    public function testAProblemTurnsGoOffUntilItIsFixed(): void
    {
        $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->projects->savePlan(1, 'A plan');
        $_ENV['FAKE_T3_READY'] = 'No running T3 Code server uses /x.';
        try {
            $this->client->request('GET', '/');
        } finally {
            unset($_ENV['FAKE_T3_READY']);
        }
        self::assertSelectorTextContains('#problems', 'T3 Code is not running.');
        self::assertSelectorTextSame('#problems pre', 't3 serve');
        $this->client->request('GET', '/projects/1');
        self::assertSelectorTextContains('#problems', 'T3 Code is not running.');
        self::assertSelectorTextSame('#go[disabled]', 'Fix 1 problem first');

        // The clock of the app stands still in tests.
        $this->database->run('UPDATE ready SET looked_at = 0');
        $this->client->request('GET', '/projects/1/now');
        self::assertSelectorNotExists('#problems');
        self::assertSelectorTextSame('#go[disabled]', 'Choose agents first');
    }

    public function testAPlan(): void
    {
        $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->client->request('GET', '/projects/1');
        self::assertSelectorTextSame('#go[disabled]', 'Choose agents first');
        $this->client->request('GET', '/projects/1/plan');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Save plan', ['plan' => "  \n"]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#plan-problem', 'Choose a file or paste a plan.');

        $plan = "\n# Shop\r\n\r\n</textarea><script>alert(1)</script>";
        $this->client->request('POST', '/projects/1/plan', ['plan' => $plan]);
        self::assertResponseRedirects('/projects/1', 303);
        $version = new GoStore($this->database)->version(1);
        $page = $this->client->request('GET', '/projects/1/plan');
        self::assertSame("\n# Shop\n\n</textarea><script>alert(1)</script>", $page->filter('#plan')->text(normalizeWhitespace: false));
        $this->client->request('GET', '/projects/1');
        self::assertSelectorTextSame('#go[disabled]', 'Choose agents first');
        $this->chooseAgents(1);
        $this->client->request('GET', '/projects/1');
        self::assertSelectorTextSame('#go:not([disabled])', 'Go');
        self::assertSelectorTextSame('#start option:first-child', 'Write the docs');

        $this->client->request('POST', '/projects/1/plan', ['plan' => str_repeat('é', 500_001)]);
        self::assertResponseStatusCodeSame(422);
        $this->projects->savePlan(1, 'Something else.');
        self::assertNotSame($version, new GoStore($this->database)->version(1), 'An old page must not start with a plan that it did not show.');
    }

    public function testAPlanFromTheRepository(): void
    {
        $shop = $this->folder.'/shop';
        mkdir($shop.'/docs');
        file_put_contents($this->folder.'/secret.md', 'secret');
        file_put_contents($shop.'/.gitignore', "ignored.md\n");
        file_put_contents($shop.'/ignored.md', 'ignored');
        file_put_contents($shop.'/code.php', 'code');
        file_put_contents($shop.'/gone.md', 'gone');
        file_put_contents($shop.'/README.MD', 'Read me');
        file_put_contents($shop.'/docs/The plan & more.md', "\u{FEFF}\n# Shop\r\n</textarea>");
        file_put_contents($shop.'/image.txt', "\0");
        file_put_contents($shop.'/long.txt', str_repeat('é', 2_000_001));
        symlink($this->folder.'/secret.md', $shop.'/link.md');
        new Process(['git', 'add', '.'], $shop)->mustRun();
        unlink($shop.'/gone.md');
        file_put_contents($shop.'/new.md', 'Not in Git yet');
        $this->projects->add('Shop', 'example/shop', $shop, 'home');
        $this->projects->savePlan(1, 'Saved');

        $page = $this->client->request('GET', '/projects/1/plan');
        self::assertSame(['', 'docs/The plan & more.md', 'image.txt', 'long.txt', 'new.md', 'README.MD'], $page->filter('#file option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        self::assertSelectorTextSame('#file option[selected]', 'docs/The plan & more.md');
        self::assertSelectorTextSame('#plan', 'Saved');

        $page = $this->client->submitForm('Use this file', [], 'GET');
        self::assertSame("\n# Shop\n</textarea>", $page->filter('#plan')->text(normalizeWhitespace: false));
        self::assertSelectorTextContains('#plan-said', 'Nothing is saved yet.');
        self::assertSame('Saved', $this->projects->plan(1));
        $this->client->submitForm('Save plan');
        self::assertSame("\n# Shop\n</textarea>", $this->projects->plan(1));

        $this->client->request('POST', '/projects/1/plan', ['plan' => '', 'file' => 'docs/The plan & more.md']);
        self::assertResponseRedirects('/projects/1', 303);
        self::assertSame("\n# Shop\n</textarea>", $this->projects->plan(1));

        $this->projects->savePlan(1, 'Saved');
        foreach (['../secret.md' => 'is not there', $this->folder.'/secret.md' => 'is not there', 'link.md' => 'is not there', 'ignored.md' => 'is not there', 'code.php' => 'is not there', 'gone.md' => 'is not there', 'image.txt' => 'not a text file', 'long.txt' => 'too long'] as $file => $message) {
            $this->client->request('GET', '/projects/1/plan', ['file' => $file]);
            self::assertSelectorTextContains('#file-problem', $message, $file);
            self::assertSelectorTextSame('#plan', 'Saved', $file);
        }
    }

    public function testANewProjectStartsWithTheLastSetup(): void
    {
        $settings = new StepSettingStore($this->database);
        $template = new Template($this->database, $this->projects);
        $first = $this->projects->add('First', 'home-office/first', '/first', 'home');
        $settings->save($first, AgentStep::Build, new StepSetting(new AgentChoice('codex', 'builder', ['reasoningEffort' => 'high']), 600));
        $settings->savePrompt($first, AgentStep::Build, 'Do [ticket] of Home-Office/First, not home-office/first-aid.');
        $settings->savePrompt($first, AgentStep::Review, 'Ask @home about it.');
        $settings->savePrompt($first, AgentStep::FixReview, 'Use ghp_'.str_repeat('a', 36));
        $settings->saveTimeLimit($first, AgentStep::FixTests, 300);
        self::assertSame([AgentStep::Review, AgentStep::FixReview], $template->leftOut($this->projects->find($first) ?? self::fail()));

        // This one was there before the app had templates.
        $second = $this->addShop();
        self::assertEquals($settings->find($first, AgentStep::Build), $settings->find($second, AgentStep::Build));
        self::assertSame('Do [ticket] of [repository], not home-office/first-aid.', $settings->prompt($second, AgentStep::Build));
        self::assertSame([null, null], [$settings->prompt($second, AgentStep::Review), $settings->prompt($second, AgentStep::FixReview)]);
        self::assertSame(300, $settings->timeLimit($second, AgentStep::FixTests));
        self::assertStringNotContainsString('Home-Office/First', (string) json_encode($this->database->select('SELECT * FROM template'), \JSON_UNESCAPED_SLASHES));

        // Neither the first project nor the template changes the second one afterwards.
        $settings->savePrompt($first, AgentStep::Build, 'Something else.');
        $template->remember($this->projects->find($first) ?? self::fail());
        self::assertSame('Do [ticket] of [repository], not home-office/first-aid.', $settings->prompt($second, AgentStep::Build));
        $this->database->run('DELETE FROM project WHERE id = :id', ['id' => $second]);
        self::assertSame('Something else.', $settings->prompt($this->addShop(), AgentStep::Build));
    }

    private function addShop(): int
    {
        $this->fake('gh', self::WRITE);
        $this->fake('t3', self::IN_T3);
        $this->client->request('POST', '/projects/new', ['name' => 'Shop', 'account' => 'home', 'repository' => 'example/shop', 'folder' => $this->folder.'/shop']);
        self::assertResponseStatusCodeSame(303);

        return (int) $this->database->select('SELECT MAX(id) AS id FROM project')[0]['id'];
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, mixed>, list<array<string, mixed>>, string, string}>
     */
    public static function problems(): iterable
    {
        yield 'no name' => [['name' => ' '], self::WRITE, [self::IN_T3], 'name', 'Give the project a name.'];
        yield 'account cannot write' => [[], self::READ, [self::IN_T3], 'account', 'home cannot write to example/shop.'];
        yield 'no such repository' => [[], ['exit' => 1, 'err' => 'Could not resolve to a Repository.'], [self::IN_T3], 'repository', 'Could not resolve to a Repository.'];
        yield 'no such folder' => [['folder' => '/nowhere'], self::WRITE, [], 'folder', 'There is no such folder'];
        yield 'folder is not a full path' => [['folder' => 'src'], self::WRITE, [], 'folder', 'There is no such folder'];
        yield 'folder is not a Git repository' => [['folder' => '/'], self::WRITE, [], 'folder', 'not a Git repository'];
        yield 'folder of another repository' => [[], ['out' => ['nameWithOwner' => 'example/op', 'viewerPermission' => 'ADMIN']], [], 'folder', 'does not belong to example/op'];
        yield 'folder is not a T3 project' => [[], self::WRITE, [self::NOT_IN_T3], 'folder', 'not a project in T3 Code'];
        yield 'T3 is not running' => [[], self::WRITE, [['exit' => 1, 'err' => 'No running T3 Code server uses /x.']], 'folder', 'could not be asked about this folder. No running'];
    }

    /**
     * @param array<string, string>      $change
     * @param array<string, mixed>       $access
     * @param list<array<string, mixed>> $t3
     */
    #[DataProvider('problems')]
    public function testAProjectThatCannotWork(array $change, array $access, array $t3, string $field, string $message): void
    {
        $this->fake('gh', $access, self::ACCOUNTS);
        $this->fake('t3', ...$t3);

        $this->client->request('POST', '/projects/new', $change + ['name' => 'Shop', 'account' => 'home', 'repository' => 'example/shop', 'folder' => $this->folder.'/shop']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorCount(1, '.problem');
        self::assertSelectorTextContains('#'.$field.'-problem', $message);
        self::assertSelectorExists('#'.$field.'[aria-invalid][autofocus][aria-describedby^="'.$field.'-problem"]');
        self::assertSelectorExists('#repository[value="example/shop"]');
        self::assertSame([], $this->projects->all());
    }

    public function testARepositoryCanOnlyBeInOneProject(): void
    {
        $this->projects->add('First', 'example/shop', '/elsewhere', 'home');
        $this->fake('gh', self::WRITE, self::ACCOUNTS);
        $this->fake('t3', self::IN_T3);
        $this->client->request('POST', '/projects/new', ['name' => 'Shop', 'account' => 'home', 'repository' => 'example/shop', 'folder' => $this->folder.'/shop']);
        self::assertSelectorTextContains('#repository-problem', 'already in the project "First"');
    }

    public function testChoosingTickets(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->chooseAgents($project);
        $first = self::epics([5 => [6 => 'Six', 7 => 'Seven'], 8 => [9 => 'Nine']]);
        $this->fake('gh', $first, $first);

        $this->client->request('GET', '/projects/1/tickets');
        self::assertSelectorCount(3, '[name="tickets[]"]');
        self::assertSelectorNotExists('[name="tickets[]"][checked]');
        self::assertSelectorTextContains('#about-6', 'By stranger. Blocked by #4, other/repo#3.');

        $this->client->submitForm('Save tickets', ['tickets' => [0 => '6', 2 => '9']]);
        self::assertResponseRedirects('/projects/1', 303);
        self::assertSame([6, 9], $this->chosen($project));
        $this->client->request('GET', '/projects/1');
        self::assertSame(['Epic 1 of 2: Epic 5', 'Epic 2 of 2: Epic 8'], $this->client->getCrawler()->filter('h2')->each(static fn ($title): string => $title->text()));

        self::assertSelectorTextContains('#now', 'Blocked by #4, other/repo#3');

        // Since then, #6 started, someone added #10 to the first epic, and #9 was closed.
        $tickets = new TicketStore($this->database, new MockClock());
        $tickets->advance($tickets->get((int) $this->projects->findTicket($project, 6)), new TicketProgress(TicketState::Building), new Happening(TicketEvent::Started));
        $later = self::epics([5 => [6 => 'Six', 7 => 'Seven', 10 => 'Ten'], 8 => []]);
        $this->fake('gh', $later, $later);
        $this->client->request('GET', '/projects/1/tickets');
        self::assertSelectorExists('#ticket-6[checked][disabled]');
        self::assertSelectorExists('#ticket-10:not([checked])');
        self::assertSelectorExists('#ticket-9[checked]:not([disabled])');

        $this->client->request('POST', '/projects/1/tickets', ['tickets' => ['10'], 'shown' => '6,7,10,9']);
        self::assertSame([6, 10], $this->chosen($project), 'A ticket that has started stays.');
        self::assertSame([['number' => 5]], $this->database->select('SELECT number FROM epic'));
    }

    public function testTicketsThatAreOnlyOnGitHubAreLinked(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->projects->addTicket($project, 6, 'Six', 5);
        $this->projects->addTicket($project, 4, 'Four', 5);
        $this->database->run("UPDATE ticket SET state = 'done' WHERE number = 4");
        $issue = static fn (int $number, array $labels = []): array => ['number' => $number, 'title' => 'Ticket <'.$number.'>', 'labels' => $labels];
        $this->fake('gh', ['tickets' => true, 'out' => [$issue(8), $issue(7), $issue(6), $issue(5, [['name' => 'epic']]), $issue(10) + ['issueType' => ['name' => 'Epic']]]]);

        $this->client->request('GET', '/projects/1');
        self::assertSelectorTextSame('[data-part=count]', '1 open ticket in the runner. Counting those on GitHub…');

        $this->client->request('GET', '/projects/1/now');
        self::assertSelectorTextSame('[data-part=count] > p', '1 open ticket in the runner, 3 on GitHub');
        self::assertSelectorTextSame('#missing summary', '2 open tickets are on GitHub but not in the runner');
        self::assertSelectorTextSame('#missing a[href="https://github.com/example/shop/issues/7"]', '#7 Ticket <7>');
        self::assertSelectorTextSame('#missing a[href="https://github.com/example/shop/issues/8"]', '#8 Ticket <8>');
        self::assertSelectorCount(2, '[data-part=count] li');

        // It does not ask again within a minute. After that a failure keeps what was known.
        $this->fake('gh', ['tickets' => true, 'exit' => 1, 'err' => 'No connection.']);
        $this->client->request('GET', '/projects/1/now');
        self::assertSelectorNotExists('[data-part=count] .notice');
        $this->database->run('UPDATE project SET github_looked_at = 0');
        $this->client->request('GET', '/projects/1/now');
        self::assertSelectorTextContains('[data-part=count] .notice', 'may be out of date. No connection.');
        self::assertSelectorCount(2, '[data-part=count] li');

        $this->fake('gh', ['tickets' => true, 'out' => [$issue(6)]]);
        $this->database->run('UPDATE project SET github_looked_at = 0');
        $this->client->request('GET', '/projects/1/now');
        self::assertSelectorTextSame('[data-part=count]', '1 open ticket in the runner, 1 on GitHub');
    }

    public function testOnlyTicketsThatWereShownCanChange(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->chooseAgents($project);
        $this->projects->addTicket($project, 7, 'Seven', 5);
        $this->fake('gh', self::epics([5 => [6 => 'Six', 7 => 'Seven', 8 => 'Eight']]), self::epics([5 => [6 => 'Six']]));

        $this->client->request('POST', '/projects/1/tickets', ['tickets' => ['6', '8', '99'], 'shown' => '6,99']);
        self::assertSame([7, 6], $this->chosen($project));

        $this->client->request('POST', '/projects/1/tickets', ['tickets' => ['6']]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame([7, 6], $this->chosen($project));
    }

    public function testNothingChangesWhenGitHubCannotBeAsked(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->chooseAgents($project);
        $this->projects->addTicket($project, 6, 'Six', 5);
        $this->fake('gh', ['exit' => 1, 'err' => 'No connection.']);
        $this->client->request('POST', '/projects/1/tickets', ['shown' => '6']);
        self::assertResponseStatusCodeSame(502);
        self::assertSelectorTextContains('.notice', 'No connection.');
        self::assertSame([6], $this->chosen($project));
    }

    public function testTheQueueScreen(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->chooseAgents($project);
        $clock = new MockClock('2027-01-01');
        $tickets = new TicketStore($this->database, $clock);
        $jobs = new JobStore($this->database, $clock);
        foreach ([1 => 10, 2 => 10, 3 => 20, 4 => 20, 5 => 20, 6 => 20, 7 => 20] as $number => $epic) {
            $this->projects->addTicket($project, $number, 'Ticket '.$number, $epic);
        }
        $this->database->run("INSERT INTO epic (project_id, number, title) VALUES (1, 10, 'Cart'), (1, 20, 'Checkout')");
        $this->database->run("UPDATE ticket SET state = CASE number WHEN 2 THEN 'skipped' ELSE 'done' END, pr_number = 100 + number WHERE number < 4");
        $this->database->run("UPDATE ticket SET state = 'fixing_tests', test_fixes = 2, pr_number = 104 WHERE number = 4");
        $jobs->start((int) $this->projects->findTicket($project, 4), 'fix_tests', 5, 'Fix it.', 'codex', 'some-model', null);
        $tickets->advance($tickets->get((int) $this->projects->findTicket($project, 5)), new TicketProgress(TicketState::Stuck, stuckReason: StuckReason::AgentAskedQuestion, stuckIn: TicketState::Building), new Happening(TicketEvent::AgentAskedQuestion, 'Which <b>one</b>?'));
        $tickets->blockedBy((int) $this->projects->findTicket($project, 6), ['#3', '#5', 'Other/repo#9']);

        $page = $this->client->request('GET', '/projects/1');

        self::assertSame(['Epic 1 of 2: Cart', 'Epic 2 of 2: Checkout'], $page->filter('h2')->each(static fn ($title): string => $title->text()));
        self::assertSelectorExists('details#epic-10:not([open])', 'An epic that is over is folded up.');
        self::assertSelectorExists('section progress[max="5"][value="1"][aria-labelledby="epic-20"]');
        $rows = $page->filter('section li')->each(static fn ($row): string => $row->text());
        self::assertSame('Done #3 Ticket 3 PR #103', $rows[0]);
        self::assertSame('Stopped #4 Ticket 4 Fixing tests, try 2 of 3 Open chat of #4 PR #104', $rows[1]);
        self::assertStringStartsWith('Stuck #5 Ticket 5 Agent asked question Which <b>one</b>? Note for the agent', $rows[2]);
        self::assertSame(3, $page->filter('section li')->eq(2)->filter('button[name=choice]')->count());
        self::assertSame('Waiting #6 Ticket 6 Blocked by #5, Other/repo#9 ⠿ ↑Move #6 up ↓Move #6 down', $rows[3], 'A blocker that is done here is not one any more.');
        self::assertSame('Waiting #7 Ticket 7 ⠿ ↑Move #7 up ↓Move #7 down', $rows[4]);
        self::assertSelectorNotExists('#now .notice');
        self::assertSelectorTextSame('#go[disabled]', 'Decide on 1 ticket first');
        self::assertSelectorExists('[data-say="#4: Fixing tests, try 2 of 3"]');

        $lock = new RunnerLock(new DataFolder($this->folder.'/data'));
        $lock->acquire();
        $go = new GoStore($this->database);
        $go->busy($project, true);
        $page = $this->client->request('GET', '/projects/1/now');
        $lock->release();
        self::assertStringStartsWith('Running #4', $page->filter('section li')->eq(1)->text());
        self::assertSelectorTextContains('.notice', 'Pausing.');

        $this->fake('gh', ['out' => []]);
        $go->stopped($project, $go->get($project)->change, ['#5 is stuck: agent asked question.']);
        $this->client->request('GET', '/projects/1');
        self::assertSelectorTextContains('#now .notice li', '#5 is stuck');
        $this->client->submitForm('skip-5');
        self::assertSame([], $go->get($project)->problems);
        self::assertResponseRedirects('/projects/1', 303);
        self::assertSame([['state' => 'skipped']], $this->database->select('SELECT state FROM ticket WHERE number = 5'));
    }

    public function testOnlyOneTicketIsShownAsRunning(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->chooseAgents($project);
        foreach ([1 => 'reviewing', 2 => 'fixing_tests', 3 => 'testing', 4 => 'waiting'] as $number => $state) {
            $this->projects->addTicket($project, $number, 'Ticket '.$number, 10);
            $this->database->run('UPDATE ticket SET state = :state WHERE number = :number', ['state' => $state, 'number' => $number]);
        }
        $tags = fn (): array => $this->client->request('GET', '/projects/1/now')->filter('.queue .tag')->each(static fn (Crawler $tag): string => $tag->text());
        self::assertSame(['Stopped', 'Queued', 'Queued', 'Waiting'], $tags());

        $lock = new RunnerLock(new DataFolder($this->folder.'/data'));
        $lock->acquire();
        new GoStore($this->database)->busy($project, true);
        self::assertSame(['Running', 'Queued', 'Queued', 'Waiting'], $tags());
        $lock->release();
        self::assertSelectorExists('[data-say^="#1: Reviewing"]');
        self::assertSelectorTextContains('.queue li:nth-child(2) .about', 'Carries on after #1');
    }

    public function testEpicsWithoutTicketsAreShownInBuildOrder(): void
    {
        $this->addShop();
        $docs = $this->projects->addTicket(1, 1, 'Write the docs', null, true);
        $this->database->run("UPDATE ticket SET state = 'done'");
        $jobs = new JobStore($this->database, new MockClock());
        $job = $jobs->start($docs, 'epics', 1, '', 'codex', 'some-model', null);
        $this->client->request('GET', '/projects/1');
        self::assertSelectorTextSame('.queue .about', 'Creating the epics, try 1');
        self::assertSelectorTextSame('.queue .tag', 'Stopped');

        $jobs->finish($job, 'completed', []);
        $this->projects->addEpic(1, 11, 'Cart');
        $this->projects->addEpic(1, 10, 'Catalog');
        $this->projects->choose(1, [], [], []);
        $page = $this->client->request('GET', '/projects/1');
        self::assertSame(['Project docs', 'Epic 1 of 2: Catalog', 'Epic 2 of 2: Cart'], $page->filter('.epic h2')->each(static fn (Crawler $title): string => $title->text()));
        self::assertSelectorTextContains('section.epic', 'No tickets yet.');
        self::assertSelectorTextSame('.queue .tag', 'Done');
    }

    public function testFindingEmptyEpicsAfterWorkHasStarted(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->chooseAgents($project);
        $this->projects->addTicket($project, 1, 'Existing ticket', 10);
        $this->fake('gh', self::epics([20 => [], 30 => [31 => 'Existing']]));
        $this->client->request('GET', '/projects/1');
        $this->client->submitForm('Find epics that need tickets');
        self::assertResponseRedirects('/projects/1', 303);
        self::assertSame(20, $this->projects->epicWithoutTickets($project));
        $this->client->followRedirect();
        self::assertSelectorTextSame('#go', 'Create tickets');
    }

    public function testAnEpicWithAStuckTicketIsNotComplete(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->chooseAgents($project);
        foreach ([1, 2, 3, 4] as $number) {
            $this->projects->addTicket($project, $number, 'Ticket '.$number, 10);
        }
        $this->database->run("UPDATE ticket SET state = 'done'");
        $this->client->request('GET', '/projects/1/now');
        self::assertSelectorTextSame('#go', 'Write the report');

        $tickets = new TicketStore($this->database, new MockClock());
        $this->database->run("UPDATE ticket SET state = 'building' WHERE number < 4");
        foreach ([1, 2, 3] as $number) {
            $tickets->advance($tickets->get((int) $this->projects->findTicket($project, $number)), new TicketProgress(TicketState::Stuck, stuckReason: StuckReason::AgentFailed, stuckIn: TicketState::Building), new Happening(TicketEvent::AgentFailed));
        }
        $this->client->request('GET', '/projects/1/now');
        self::assertSelectorNotExists('details.epic');
        self::assertSelectorTextSame('#go[disabled]', 'Decide on 3 tickets first');
    }

    public function testPressingGo(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->chooseAgents($project);
        $this->projects->addTicket($project, 6, 'Six', null);
        $go = new GoStore($this->database);

        $page = $this->client->request('GET', '/projects/1');
        self::assertSame('Start #6', $page->filter('#go')->text());
        self::assertSame(['pr', 'epic', 'project'], $page->filter('#until option')->each(static fn ($option): string => (string) $option->attr('value')));
        $old = $page->selectButton('go')->form(['until' => 'pr']);

        $this->client->submit($old);
        self::assertResponseRedirects('/projects/1', 303);
        self::assertSame([true, StopAt::Pr], [$go->get($project)->going, $go->get($project)->stopAt]);
        $change = $go->get($project)->change;

        $this->client->submit($old);
        self::assertResponseRedirects('/projects/1?moved=1', 303);
        self::assertSame($change, $go->get($project)->change, 'A second click changes nothing.');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .notice', 'things had moved on');
        self::assertSelectorTextContains('#now .notice', 'the runner is not on');

        $this->client->submitForm('change', ['until' => 'project']);
        self::assertSame([true, StopAt::Project], [$go->get($project)->going, $go->get($project)->stopAt]);
        $this->client->request('GET', '/projects/1');
        $this->client->submitForm('Pause');
        self::assertFalse($go->get($project)->going);

        $this->client->request('POST', '/projects/1/go', ['action' => 'go', 'until' => 'never']);
        self::assertResponseStatusCodeSame(400);
    }

    public function testAProjectThatIsUnderWayStartsAtALaterStep(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->chooseAgents($project);
        $go = new GoStore($this->database);
        $page = $this->client->request('GET', '/projects/1');
        self::assertSame(['Write the docs', 'Create epics', 'Create tickets', 'Build tickets', 'Write the report'], $page->filter('#start option')->each(static fn (Crawler $option): string => $option->text()));
        $form = static function (string $start) use ($page): Form {
            // The browser enables the selected start step's stopping points.
            foreach ($page->filter('#until option') as $option) {
                if ($option instanceof \DOMElement) {
                    $option->removeAttribute('disabled');
                }
            }

            return $page->selectButton('go')->form([
                'start' => $start,
                'until' => match ($start) {
                    'epics' => 'epics-created',
                    'tickets' => 'next-epic-ticketed',
                    default => 'epic',
                },
            ]);
        };

        $this->client->submit($form('docs'));
        self::assertResponseRedirects('/projects/1/plan', 303);
        $this->client->submit($form('build'));
        self::assertResponseRedirects('/projects/1/tickets', 303);

        $this->fake('gh', ['exit' => 1, 'err' => 'No connection.'], self::epics([5 => [6 => 'Six']]), self::epics([5 => [6 => 'Six'], 8 => []]));
        $this->client->submit($form('tickets'));
        self::assertResponseStatusCodeSame(502);
        self::assertSelectorTextContains('#refused', 'No connection.');
        $this->client->submit($form('tickets'));
        self::assertResponseStatusCodeSame(409);
        self::assertSelectorTextContains('#refused', 'no open epic without tickets');
        self::assertFalse($go->get($project)->going);

        $this->client->submit($form('tickets'));
        self::assertResponseRedirects('/projects/1', 303);
        self::assertTrue($go->get($project)->going);
        self::assertSame([8 => 'Epic 8'], $this->projects->plannedEpics($project), 'The other one has tickets.');
        $this->client->followRedirect();
        self::assertSelectorNotExists('#start');
        self::assertSelectorTextSame('#go', 'Pause');
        self::assertSelectorExists('#stop-options[hidden]');
        self::assertSelectorNotExists('#change');
        self::assertSame(StopAt::NextEpicTicketed, $go->get($project)->stopAt);

        $this->client->submit($form('epics'));
        self::assertResponseRedirects('/projects/1?moved=1', 303, 'It has started since.');
        $this->projects->addTicket($project, 1, 'Create the tickets of the epics', null, true);
        $this->client->request('GET', '/projects/1/plan');
        self::assertSelectorTextContains('.notice', 'did not start with the docs');
        $this->client->request('POST', '/projects/1/go', ['action' => 'go', 'until' => 'pr', 'start' => 'nowhere']);
        self::assertResponseStatusCodeSame(400);
    }

    public function testMovingAWaitingTicket(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
        $this->chooseAgents($project);
        foreach ([1 => 10, 2 => 10, 3 => 10, 4 => 10, 5 => 10, 6 => 20] as $number => $epic) {
            $this->projects->addTicket($project, $number, 'Ticket '.$number, $epic);
        }
        $this->database->run("UPDATE ticket SET state = CASE number WHEN 1 THEN 'done' ELSE 'skipped' END WHERE number IN (1, 3)");
        $tickets = new TicketStore($this->database, new MockClock());
        $tickets->blockedBy((int) $this->projects->findTicket($project, 5), ['#1', '#4']);

        $page = $this->client->request('GET', '/projects/1');
        self::assertSame(['2', '4', '5'], $page->filter('[data-waiting]')->each(static fn ($row): string => (string) $row->attr('data-waiting')), 'The only waiting ticket of an epic has nowhere to go.');
        self::assertSelectorExists('#up-2[disabled]');
        self::assertSelectorExists('#down-5[disabled]');
        self::assertSelectorTextSame('#go', 'Start #2');
        $go = $page->selectButton('go')->form();

        $this->client->submitForm('down-2');
        self::assertResponseRedirects('/projects/1', 303);
        self::assertSame([1, 4, 3, 2, 5, 6], $this->chosen($project), 'The others stay where they are.');
        $this->client->request('POST', '/projects/1/tickets/2/move', ['before' => '5']);
        self::assertSame([1, 4, 3, 2, 5, 6], $this->chosen($project), 'The same move again changes nothing.');
        $this->client->request('GET', '/projects/1');
        self::assertSelectorTextSame('#go', 'Start #4');
        $this->client->submit($go);
        self::assertResponseRedirects('/projects/1?moved=1', 303, 'That button said that it starts another ticket.');

        foreach ([
            [5, 4, '#5 was not moved, because it is blocked by #4 and cannot go ahead of it.'],
            [4, 0, '#4 was not moved, because it blocks #5 and cannot go after it.'],
            [1, 0, '#1 cannot be moved, because it is not waiting any more.'],
            [3, 0, '#3 cannot be moved, because it is not waiting any more.'],
            [2, 1, '#2 was not moved, because #1 is not waiting in the same epic any more.'],
            [2, 6, '#2 was not moved, because #6 is not waiting in the same epic any more.'],
        ] as [$number, $before, $reason]) {
            $this->client->request('POST', '/projects/1/tickets/'.$number.'/move', ['before' => (string) $before]);
            self::assertResponseStatusCodeSame(409);
            self::assertSelectorTextSame('#refused', $reason);
            self::assertSame([1, 4, 3, 2, 5, 6], $this->chosen($project));
        }

        $tickets->blockedBy((int) $this->projects->findTicket($project, 4), ['#2']);
        $this->client->request('POST', '/projects/1/tickets/5/move', ['before' => '2']);
        self::assertSame([1, 4, 3, 5, 2, 6], $this->chosen($project), 'That #4 already came before its blocker is no reason to refuse another move.');
        $this->client->request('POST', '/projects/1/tickets/5/move');
        self::assertResponseStatusCodeSame(400);
    }

    public function testAnotherWebsiteCannotSendAForm(): void
    {
        foreach (['cross-site', 'same-site', 'none', ''] as $from) {
            $this->client->request('POST', '/projects/new', ['name' => 'Shop'], server: ['HTTP_SEC_FETCH_SITE' => $from]);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('POST', '/projects/1/go', ['action' => 'go'], server: ['HTTP_SEC_FETCH_SITE' => $from]);
            self::assertResponseStatusCodeSame(403);
        }
    }

    /**
     * @param array<int, array<int, string>> $epics
     *
     * @return array<string, mixed>
     */
    private static function epics(array $epics): array
    {
        $nodes = [];
        foreach ($epics as $number => $tickets) {
            $subIssues = [];
            foreach ($tickets as $ticket => $title) {
                $subIssues[] = [
                    'number' => $ticket, 'title' => $title, 'state' => 'OPEN', 'author' => ['login' => 'stranger'], 'repository' => ['nameWithOwner' => 'example/shop'], 'labels' => ['nodes' => []],
                    'blockedBy' => ['totalCount' => 2, 'nodes' => [
                        ['number' => 4, 'state' => 'OPEN', 'repository' => ['nameWithOwner' => 'example/shop']],
                        ['number' => 3, 'state' => 'OPEN', 'repository' => ['nameWithOwner' => 'other/repo']],
                    ]],
                ];
            }
            $nodes[] = ['number' => $number, 'title' => 'Epic '.$number, 'subIssues' => ['totalCount' => \count($subIssues), 'nodes' => $subIssues]];
        }

        return ['out' => [['data' => ['repository' => ['nameWithOwner' => 'example/shop', 'issues' => ['nodes' => $nodes]]]]]];
    }

    private function chooseAgents(int $project): void
    {
        foreach ([AgentStep::Build, AgentStep::Review] as $step) {
            new StepSettingStore($this->database)->save($project, $step, new StepSetting(new AgentChoice('codex', 'some-model')));
        }
    }

    /**
     * @return list<int>
     */
    private function chosen(int $project): array
    {
        return array_map(static fn (array $row): int => (int) $row['number'], $this->projects->tickets($project));
    }

    /**
     * @param array<string, mixed> ...$replies
     */
    private function fake(string $command, array ...$replies): void
    {
        file_put_contents($this->folder.'/'.$command, json_encode($replies, \JSON_THROW_ON_ERROR));
    }
}
