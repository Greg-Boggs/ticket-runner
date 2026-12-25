<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Prompt\PromptText;
use App\Runner\AgentStep;
use App\Runner\Finding;
use App\Runner\StepSetting;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\FindingStore;
use App\Storage\ProjectStore;
use App\Storage\StepSettingStore;
use App\T3\AgentChoice;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;

final class SetupControllerTest extends WebTestCase
{
    private string $folder;
    private KernelBrowser $client;
    private StepSettingStore $settings;
    private Database $database;
    private ProjectStore $projects;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        mkdir($this->folder.'/userdata', recursive: true);
        $_ENV['TICKET_RUNNER_DATA'] = $_SERVER['TICKET_RUNNER_DATA'] = $this->folder.'/data';
        $_ENV['T3CODE_HOME'] = $_SERVER['T3CODE_HOME'] = $this->folder;
        $_ENV['T3_COMMAND'] = $_SERVER['T3_COMMAND'] = __DIR__.'/../Fake/t3';
        $_ENV['FAKE_T3'] = $this->folder.'/t3';
        $_ENV['GH_COMMAND'] = $_SERVER['GH_COMMAND'] = __DIR__.'/../Fake/gh';
        file_put_contents($this->folder.'/t3', '[]');
        $this->offer(['codex' => ['gpt-9' => ['low', 'high'], 'gpt-1' => ['low']], 'claudeAgent' => ['opus-9' => ['low', 'max'], 'haiku-9' => []]]);
        $model = static fn (string $slug, string $status = 'current'): array => ['slug' => $slug, 'name' => strtoupper($slug), 'status' => $status];
        file_put_contents($this->folder.'/userdata/model-manifest.json', json_encode(['manifest' => ['providers' => [
            'codex' => ['defaults' => ['chat' => 'gpt-9'], 'models' => [$model('gpt-secret'), $model('gpt-9'), $model('gpt-1', 'legacy')]],
            'claudeAgent' => ['defaults' => ['chat' => 'gone'], 'models' => [$model('opus-9'), $model('haiku-9')]],
            'antigravity' => ['models' => [$model('gemini-9')]],
        ]]], \JSON_THROW_ON_ERROR));
        $this->client = self::createClient(server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $database = $this->database = new Database(new DataFolder($this->folder.'/data'), __DIR__.'/../../migrations');
        $this->projects = new ProjectStore($database, new MockClock());
        $this->projects->add('Shop', 'example/shop', '/shop', 'someone');
        $this->settings = new StepSettingStore($database);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (['TICKET_RUNNER_DATA', 'T3CODE_HOME', 'T3_COMMAND', 'FAKE_T3', 'FAKE_T3_MODELS', 'GH_COMMAND'] as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
        (new Filesystem())->remove($this->folder);
    }

    public function testItShowsWhatAgentsMayDo(): void
    {
        $this->client->request('GET', '/projects/1/setup');
        self::assertSelectorTextContains('#permission', 'could not find out');
        self::assertSelectorNotExists('#resumes');

        file_put_contents($this->folder.'/userdata/settings.json', '{"x": 1}');
        $this->client->request('GET', '/projects/1/setup');
        self::assertSelectorTextContains('#permission', 'Full access.');
        self::assertSelectorTextContains('#resumes', 'Resume after usage limits');
    }

    public function testTheMenusOfferWhatT3Offers(): void
    {
        $page = $this->client->request('GET', '/projects/1/setup');
        self::assertResponseIsSuccessful();
        self::assertSame(['Write the docs', 'Create the epics', 'Create the tickets', 'Do the ticket', 'Fix the tests', 'Review the PR', 'Fix the review', 'Fix a merge conflict', 'Write the report'], $page->filter('legend')->each(static fn (Crawler $legend): string => $legend->text()));
        self::assertSame(['Choose an agent', 'Codex', 'Claude'], self::options($page, 'build-agent'), 'T3 has no working Antigravity.');
        self::assertSame(['Same as “Do the ticket”', 'Codex', 'Claude'], self::options($page, 'fix_tests-agent'));
        self::assertJsonStringEqualsJsonString((string) json_encode([
            'codex' => ['name' => 'Codex', 'first' => 'gpt-9', 'models' => ['gpt-9' => ['name' => 'GPT-9', 'isOlder' => false, 'efforts' => ['low', 'high']], 'gpt-1' => ['name' => 'GPT-1', 'isOlder' => true, 'efforts' => ['low']]]],
            'claudeAgent' => ['name' => 'Claude', 'first' => 'opus-9', 'models' => ['opus-9' => ['name' => 'OPUS-9', 'isOlder' => false, 'efforts' => ['low', 'max']], 'haiku-9' => ['name' => 'HAIKU-9', 'isOlder' => false, 'efforts' => []]]],
        ]), (string) $page->filter('#setup')->attr('data-agents'));

        // It asks once a day, or when you say so.
        $this->offer(['codex' => ['gpt-9' => ['low']]]);
        self::assertCount(3, self::options($this->client->request('GET', '/projects/1/setup'), 'build-agent'));
        $this->client->submitForm('Look again');
        self::assertResponseRedirects('/projects/1/setup', 303);
        self::assertSame(['Choose an agent', 'Codex'], self::options($this->client->followRedirect(), 'build-agent'));
    }

    public function testSavingChoices(): void
    {
        $this->settings->save(1, AgentStep::Build, new StepSetting(new AgentChoice('codex', 'gpt-9', ['reasoningEffort' => 'low', 'serviceTier' => 'fast']), 60));
        $this->settings->save(1, AgentStep::FixTests, new StepSetting(new AgentChoice('codex', 'gpt-1')));

        $this->save(['build' => ['codex', 'gpt-9', 'high'], 'review' => ['claudeAgent', 'opus-9', 'max'], 'fix_review' => ['claudeAgent', 'haiku-9', '']]);

        self::assertResponseRedirects('/projects/1/setup?saved=1', 303);
        self::assertEquals(new StepSetting(new AgentChoice('codex', 'gpt-9', ['serviceTier' => 'fast', 'reasoningEffort' => 'high']), 60), $this->settings->find(1, AgentStep::Build));
        self::assertEquals(new StepSetting(new AgentChoice('claudeAgent', 'opus-9', ['effort' => 'max'])), $this->settings->find(1, AgentStep::Review));
        self::assertEquals(new StepSetting(new AgentChoice('claudeAgent', 'haiku-9')), $this->settings->find(1, AgentStep::FixReview));
        self::assertNull($this->settings->find(1, AgentStep::FixTests), 'It is the same as the build step again.');

        $page = $this->client->followRedirect();
        self::assertSelectorTextContains('.good', 'It applies from the next job.');
        self::assertSame('gpt-9', $page->filter('#build-model option[selected]')->attr('value'));
        self::assertSame('high', $page->filter('#build-effort option[selected]')->attr('value'));
        self::assertCount(4, $this->database->select('SELECT step FROM template'), 'New projects start with it.');
    }

    public function testNothingIsSavedIfOneChoiceIsWrong(): void
    {
        foreach ([
            [['', '', ''], 'Choose an agent and a model.'],
            [['codex', 'gpt-secret', ''], 'T3 Code does not offer the model "gpt-secret" for Codex.'],
            [['codex', 'gpt-1', 'high'], 'gpt-1 has no effort "high".'],
            [['claudeAgent', 'haiku-9', 'low'], 'haiku-9 has no effort to choose.'],
            [['antigravity', 'gemini-9', ''], 'Antigravity is not ready in T3 Code.'],
            [['codex', '--worktree', ''], 'Names of agents and models have no spaces or special characters.'],
        ] as [$review, $problem]) {
            $this->save(['build' => ['codex', 'gpt-9', ''], 'review' => $review]);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('#review-problem', $problem);
            self::assertSelectorExists('#review-agent[aria-invalid=true][autofocus]');
            self::assertNull($this->settings->find(1, AgentStep::Build));
        }
    }

    public function testASavedModelThatIsGone(): void
    {
        $this->save(['build' => ['codex', 'gpt-1', 'low'], 'review' => ['codex', 'gpt-9', 'high']]);
        $this->offer(['codex' => ['gpt-9' => ['low']]]);
        $page = $this->client->request('GET', '/projects/1/setup');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#build-problem', 'does not offer the model "gpt-1"');
        self::assertSelectorTextContains('#review-problem', 'gpt-9 has no effort "high".');
        self::assertSame(['build', 'review'], array_keys($this->settings->problems(1)));
        self::assertSame('gpt-1', $page->filter('#build-model option[selected]')->attr('value'), 'It never picks another one by itself.');

        $this->save(['build' => ['codex', 'gpt-9', 'low'], 'review' => ['codex', 'gpt-9', '']]);
        self::assertSame([], $this->settings->problems(1));
    }

    public function testWithoutT3sFileYouWriteTheNames(): void
    {
        unlink($this->folder.'/userdata/model-manifest.json');
        $this->client->request('GET', '/projects/1/setup');
        self::assertSelectorTextContains('.notice', 'Write the names as T3 Code uses them.');
        $this->client->submitForm('Save', ['build[agent]' => 'codex', 'build[model]' => 'gpt-9', 'build[effort]' => 'high', 'review[agent]' => 'claudeAgent', 'review[model]' => 'opus-8']);
        self::assertSelectorTextContains('#review-problem', 'does not offer the model "opus-8"');
        self::assertInputValueSame('review[model]', 'opus-8');
        $this->client->submitForm('Save', ['review[model]' => 'opus-9']);
        self::assertResponseRedirects('/projects/1/setup?saved=1');
    }

    public function testEditingAPrompt(): void
    {
        $this->save(['build' => ['codex', 'gpt-9', ''], 'review' => ['codex', 'gpt-9', '']]);
        $this->client->request('GET', '/projects/1/setup');
        self::assertSame(PromptText::original(AgentStep::Build), $this->client->getCrawler()->filter('#build-prompt')->text(normalizeWhitespace: false));
        self::assertSame(['ticket', 'ticket text', 'repository', 'branch', 'main branch'], $this->client->getCrawler()->filter('.step')->eq(3)->filter('[data-insert]')->each(static fn (Crawler $button): string => $button->text()));

        $this->client->submitForm('Save', ['build[prompt]' => "Do [tickets].\r\nNow.", 'build[minutes]' => '5000']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#build-prompt-problem', 'nothing to fill in for [tickets]');
        self::assertSelectorTextContains('#build-minutes-problem', 'from 1 to 1440');
        self::assertSelectorTextContains('#build-prompt', 'Do [tickets].');
        self::assertCount(1, $this->client->getCrawler()->filter('details[open]'));
        self::assertNull($this->settings->prompt(1, AgentStep::Build));

        $this->client->submitForm('Save', ['build[prompt]' => "Do [ticket].\r\nNow.", 'build[minutes]' => '30', 'fix_tests[minutes]' => '10']);
        self::assertResponseRedirects('/projects/1/setup?saved=1');
        self::assertSame("Do [ticket].\nNow.", $this->settings->prompt(1, AgentStep::Build));
        self::assertSame([1800, 600], [$this->settings->timeLimit(1, AgentStep::Build), $this->settings->timeLimit(1, AgentStep::FixTests)]);
        self::assertNull($this->settings->prompt(1, AgentStep::Review), 'The original is not saved.');
        self::assertNull($this->settings->find(1, AgentStep::FixTests), 'It still uses the build step\'s agent.');
        $this->client->followRedirect();
        self::assertAnySelectorTextContains('summary', 'your own prompt');

        // What "Restore the original" puts back.
        $this->client->submitForm('Save', ['build[prompt]' => (string) $this->client->getCrawler()->filter('.step')->eq(3)->filter('[data-original]')->attr('data-original')]);
        self::assertNull($this->settings->prompt(1, AgentStep::Build));
    }

    public function testPreview(): void
    {
        self::assertSame('Choose tickets first. The preview needs one to fill in.', $this->preview('build', 'Do [ticket].')['problem'] ?? null);
        self::assertStringContainsString('[findings] cannot be filled in at this step.', (string) json_encode($this->preview('build', '[findings]')));

        foreach ([5 => 'done', 6 => 'waiting', 7 => 'waiting'] as $number => $state) {
            $this->projects->addTicket(1, $number, 'Ticket '.$number, null);
            $this->database->run('UPDATE ticket SET state = :state WHERE number = :number', ['state' => $state, 'number' => $number]);
        }
        $this->database->run("UPDATE ticket SET pr_number = 50, tested_commit = 'abc' WHERE number = 5");
        self::assertSame(['ticket' => 6, 'text' => 'Do #6 on ticket/6.', 'notes' => []], $this->preview('build', 'Do [ticket] on [branch].'));

        $prefix = 'The branch ticket/5 is now at commit abc. If your worktree is not at that commit, someone else pushed. Fetch the branch and move to it before you do anything else.';
        $madeUp = $this->preview('fix_review', '[PR]: [findings]');
        self::assertStringStartsWith($prefix."\n\n#50: 1. [medium]", \is_string($madeUp['text'] ?? null) ? $madeUp['text'] : '');
        self::assertSame(['#5 has no review findings now, so an example is shown.'], $madeUp['notes']);
        new FindingStore($this->database)->save(1, [new Finding(1, 'high', 'a.php', 'It uses [PR].')]);
        self::assertSame(['ticket' => 5, 'text' => $prefix."\n\n#50: 1. [high] a.php: It uses [PR].", 'notes' => []], $this->preview('fix_review', '[PR]: [findings]'));
        self::assertSame(['ticket' => 5, 'text' => 'Look at #50, abc.', 'notes' => []], $this->preview('review', 'Look at [PR], [commit].'));
    }

    public function testPreviewOfTheDocs(): void
    {
        $this->projects->addTicket(1, 6, 'Ticket 6', null);
        self::assertSame(['ticket' => 1, 'text' => 'Do #1 from: What you want to have built.', 'notes' => ['The ticket for the docs is not made yet, so its number is an example.', '#1 has no plan now, so an example is shown.']], $this->preview('docs', 'Do [ticket] from: [plan]'));
        $this->projects->savePlan(1, 'A shop with [PR] in it.');
        $this->projects->addTicket(1, 7, 'Write the docs', null, true);
        self::assertSame(['ticket' => 7, 'text' => 'Do #7 from: A shop with [PR] in it.', 'notes' => []], $this->preview('docs', 'Do [ticket] from: [plan]'));
        self::assertSame(6, $this->preview('build', 'Do [ticket].')['ticket'] ?? null);
        self::assertSame(['ticket' => 7, 'text' => 'Split example/shop.', 'notes' => []], $this->preview('epics', 'Split [repository].'));
        self::assertSame(['ticket' => 7, 'text' => "Split #12:\n- #12 A part of the project (no tickets yet)", 'notes' => ['#7 has no epic now, so an example is shown.']], $this->preview('tickets', "Split [epic]:\n[all epics]"));
        $this->projects->addEpic(1, 10, 'Cart');
        self::assertSame(['ticket' => 7, 'text' => "Split #10:\n- #10 Cart (no tickets yet)", 'notes' => []], $this->preview('tickets', "Split [epic]:\n[all epics]"));
    }

    /**
     * @return array<mixed>
     */
    private function preview(string $step, string $prompt): array
    {
        $this->client->request('POST', '/projects/1/setup/preview', ['step' => $step, 'prompt' => $prompt]);

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    public function testWhenT3DoesNotAnswer(): void
    {
        $_ENV['FAKE_T3_MODELS'] = '';
        $this->client->request('GET', '/projects/1/setup');
        self::assertResponseStatusCodeSame(502);
        self::assertSelectorTextContains('.notice', 'No running T3 Code server');
    }

    /**
     * @param array<string, array{string, string, string}> $choices
     */
    private function save(array $choices): void
    {
        $this->client->request('POST', '/projects/1/setup', array_map(static fn (array $choice): array => array_combine(['agent', 'model', 'effort'], $choice), $choices));
    }

    /**
     * @param array<string, array<string, list<string>>> $models
     */
    private function offer(array $models): void
    {
        $_ENV['FAKE_T3_MODELS'] = json_encode($models, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    private static function options(Crawler $page, string $menu): array
    {
        return $page->filter('#'.$menu.' option')->each(static fn (Crawler $option): string => $option->text());
    }
}
