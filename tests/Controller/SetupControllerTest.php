<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Runner\AgentStep;
use App\Runner\StepSetting;
use App\Storage\Database;
use App\Storage\DataFolder;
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

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        mkdir($this->folder.'/userdata', recursive: true);
        $_ENV['TICKET_RUNNER_DATA'] = $_SERVER['TICKET_RUNNER_DATA'] = $this->folder.'/data';
        $_ENV['T3CODE_HOME'] = $_SERVER['T3CODE_HOME'] = $this->folder;
        $_ENV['T3_COMMAND'] = $_SERVER['T3_COMMAND'] = __DIR__.'/../Fake/t3';
        $_ENV['FAKE_T3'] = $this->folder.'/t3';
        file_put_contents($this->folder.'/t3', '[]');
        $this->offer(['codex' => ['gpt-9' => ['low', 'high'], 'gpt-1' => ['low']], 'claudeAgent' => ['opus-9' => ['low', 'max'], 'haiku-9' => []]]);
        $model = static fn (string $slug, string $status = 'current'): array => ['slug' => $slug, 'name' => strtoupper($slug), 'status' => $status];
        file_put_contents($this->folder.'/userdata/model-manifest.json', json_encode(['manifest' => ['providers' => [
            'codex' => ['defaults' => ['chat' => 'gpt-9'], 'models' => [$model('gpt-secret'), $model('gpt-9'), $model('gpt-1', 'legacy')]],
            'claudeAgent' => ['defaults' => ['chat' => 'gone'], 'models' => [$model('opus-9'), $model('haiku-9')]],
            'antigravity' => ['models' => [$model('gemini-9')]],
        ]]], \JSON_THROW_ON_ERROR));
        $this->client = self::createClient(server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $database = new Database(new DataFolder($this->folder.'/data'), __DIR__.'/../../migrations');
        new ProjectStore($database, new MockClock())->add('Shop', 'example/shop', '/shop', 'someone');
        $this->settings = new StepSettingStore($database);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (['TICKET_RUNNER_DATA', 'T3CODE_HOME', 'T3_COMMAND', 'FAKE_T3', 'FAKE_T3_MODELS'] as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
        (new Filesystem())->remove($this->folder);
    }

    public function testTheMenusOfferWhatT3Offers(): void
    {
        $page = $this->client->request('GET', '/projects/1/setup');
        self::assertResponseIsSuccessful();
        self::assertSame(['Do the ticket', 'Fix the tests', 'Review the PR', 'Fix the review', 'Fix a merge conflict'], $page->filter('legend')->each(static fn (Crawler $legend): string => $legend->text()));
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

    public function testWhenT3DoesNotAnswer(): void
    {
        unset($_ENV['FAKE_T3_MODELS'], $_SERVER['FAKE_T3_MODELS']);
        $down = ['exit' => 1, 'err' => 'No running T3 Code server uses /x.'];
        file_put_contents($this->folder.'/t3', json_encode(array_fill(0, 20, $down)));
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
