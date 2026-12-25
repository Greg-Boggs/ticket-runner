<?php

declare(strict_types=1);

namespace App\Tests\T3;

use App\T3\PermissionMode;
use App\T3\Settings;
use App\T3\T3;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Tried with t3 0.1.17: a new thread gets the mode of its project, or else the one for all projects.
 */
final class SettingsTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        mkdir($this->folder.'/userdata', recursive: true);
        $_ENV['FAKE_T3'] = $this->folder.'/t3';
    }

    protected function tearDown(): void
    {
        unset($_ENV['FAKE_T3']);
        (new Filesystem())->remove($this->folder);
    }

    /**
     * @return iterable<string, array{string, list<mixed>, ?PermissionMode, ?bool}>
     */
    public static function files(): iterable
    {
        $thread = ['out' => [['threadId' => '1', 'projectId' => 'shop']]];
        yield 'T3 leaves out what was never changed' => ['{"x": 1}', [], PermissionMode::FullAccess, false];
        yield 'for all projects' => ['{"defaultRuntimeMode": "auto", "autoResumeLimitedThreads": true}', [], PermissionMode::Auto, true];
        yield 'for this project' => ['{"projectSettingsOverrides": {"shop": {"defaultRuntimeMode": "approval-required"}}}', [$thread], PermissionMode::Supervised, false];
        yield 'for another project' => ['{"projectSettingsOverrides": {"other": {"defaultRuntimeMode": "auto"}}}', [$thread], PermissionMode::FullAccess, false];
        yield 'for a project that may be this one' => ['{"projectSettingsOverrides": {"other": {"defaultRuntimeMode": "auto"}}}', [['out' => []]], null, false];
        yield 'another project changed something else' => ['{"projectSettingsOverrides": {"other": {"branchNamePrefix": "x"}}}', [], PermissionMode::FullAccess, false];
        yield 'a mode from the future' => ['{"defaultRuntimeMode": "dreaming"}', [], null, false];
        yield 'a broken file' => ['{', [], null, null];
    }

    /**
     * @param list<mixed> $replies
     */
    #[DataProvider('files')]
    public function testWhatTheFileSays(string $file, array $replies, ?PermissionMode $mode, ?bool $resumes): void
    {
        file_put_contents($this->folder.'/userdata/settings.json', $file);
        file_put_contents($this->folder.'/t3', json_encode($replies, \JSON_THROW_ON_ERROR));
        $settings = new Settings(new T3(__DIR__.'/../Fake/t3'), $this->folder);
        self::assertSame($mode, $settings->permissionMode('/shop'));
        self::assertSame($resumes, $settings->resumesAfterLimits());
        self::assertSame('[]', file_get_contents($this->folder.'/t3'));
    }
}
