<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Runner\Happening;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\ProjectStore;
use App\Storage\TicketStore;
use App\Ticket\TicketEvent;
use App\Ticket\TicketProgress;
use App\Ticket\TicketState;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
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
        self::assertResponseRedirects('/projects/1/tickets', 303);
        $project = $this->projects->find(1);
        self::assertNotNull($project);
        self::assertSame(['Shop', 'example/shop', 'work', $this->folder.'/shop'], [$project->name, $project->repository->name, $project->repository->account, $project->folder]);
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
        self::assertSame(['#5 Epic 5', '#8 Epic 8'], $this->client->getCrawler()->filter('h2')->each(static fn ($title): string => $title->text()));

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

    public function testOnlyTicketsThatWereShownCanChange(): void
    {
        $project = $this->projects->add('Shop', 'example/shop', '/shop', 'home');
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
        $this->projects->addTicket($project, 6, 'Six', 5);
        $this->fake('gh', ['exit' => 1, 'err' => 'No connection.']);
        $this->client->request('POST', '/projects/1/tickets', ['shown' => '6']);
        self::assertResponseStatusCodeSame(502);
        self::assertSelectorTextContains('.notice', 'No connection.');
        self::assertSame([6], $this->chosen($project));
    }

    public function testAnotherWebsiteCannotSendAForm(): void
    {
        foreach (['cross-site', 'same-site', 'none', ''] as $from) {
            $this->client->request('POST', '/projects/new', ['name' => 'Shop'], server: ['HTTP_SEC_FETCH_SITE' => $from]);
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
