<?php

declare(strict_types=1);

namespace App\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs install.sh with a stand-in for the program. packaging/smoke-test.sh does the same with the real one.
 */
final class InstallTest extends TestCase
{
    private const string FILE = 'ticket-runner-linux-x86_64';

    private string $folder;
    private string $home;
    private string $program;
    private Filesystem $files;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        $this->home = $this->folder.'/my home';
        $this->program = $this->home.'/.local/bin/ticket-runner';
        $this->files = new Filesystem();
        $this->release('v1.0.0', "#!/bin/sh\necho Ticket Runner 1.0.0\n");
        // Stands in for systemctl, and writes down what it was asked.
        $this->files->dumpFile($this->folder.'/bin/systemctl', "#!/bin/sh\necho \"\$*\" >> '{$this->folder}/systemctl.calls'\n");
        chmod($this->folder.'/bin/systemctl', 0755);
        $this->files->mkdir($this->home);
    }

    protected function tearDown(): void
    {
        $this->files->remove($this->folder);
    }

    public function testInstalling(): void
    {
        $install = $this->install('--version', '1.0.0');
        self::assertTrue($install->isSuccessful(), $install->getErrorOutput());
        self::assertStringContainsString('Installed Ticket Runner 1.0.0', $install->getOutput());
        self::assertTrue(is_executable($this->program));
        self::assertSame(['.', '..', 'ticket-runner'], scandir(\dirname($this->program)), 'Nothing is left of the download.');
        self::assertFileDoesNotExist($this->home.'/.config', 'It does not start at login by itself.');
    }

    public function testADownloadThatIsNotRightLeavesTheOldProgram(): void
    {
        $this->install('--version', 'v1.0.0');

        $this->release('v2.0.0', "#!/bin/sh\necho Ticket Runner 2.0.0\n");
        file_put_contents($this->folder.'/releases/v2.0.0/'.self::FILE, "#\n", \FILE_APPEND);
        self::assertStringContainsString('does not match its checksum', $this->failToInstall('v2.0.0'));

        $this->files->remove($this->folder.'/releases/v2.0.0/'.self::FILE.'.sha256');
        self::assertStringContainsString('Could not download the checksum', $this->failToInstall('v2.0.0'));

        $this->release('v3.0.0', "#!/bin/sh\nexit 1\n");
        self::assertStringContainsString('does not start on this computer', $this->failToInstall('v3.0.0'));
        self::assertStringContainsString('Is there such a version?', $this->failToInstall('v4.0.0'));
    }

    public function testAnUpdateUpgradesTheDataFirst(): void
    {
        $this->install('--version', 'v1.0.0');
        $data = $this->home.'/.local/share/ticket-runner/ticket-runner.sqlite';
        $this->files->dumpFile($data, 'old');
        $this->files->dumpFile($this->home.'/.cache/ticket-runner/old/app', 'x');
        $this->files->dumpFile(\dirname($data).'/runner.lock', '');

        $program = "#!/bin/sh\nif [ \"$1\" = data:upgrade ]; then\n    %s\nelse\n    echo Ticket Runner 2.0.0\nfi\n";
        $this->release('v2.0.0', \sprintf($program, 'echo No such column. >&2; exit 1'));
        self::assertStringContainsString("No such column.\nYour data could not be upgraded", $this->failToInstall('v2.0.0'));

        $this->release('v2.0.0', \sprintf($program, "printf new > '$data'"));
        $lock = fopen(\dirname($data).'/runner.lock', 'r');
        self::assertIsResource($lock);
        flock($lock, \LOCK_EX);
        self::assertStringContainsString('is working on a ticket', $this->failToInstall('v2.0.0'));
        self::assertStringEqualsFile($data, 'old');
        fclose($lock);

        $update = $this->install('--version', 'v2.0.0');
        self::assertStringContainsString('Installed Ticket Runner 2.0.0', $update->getOutput());
        self::assertStringEqualsFile($data, 'new');
        self::assertFileDoesNotExist($this->home.'/.cache/ticket-runner');
    }

    public function testTheLatestVersion(): void
    {
        $this->install('--version', 'v1.0.0');
        // Stands in for the answer of GitHub.
        $curl = "#!/bin/sh\ncase \"$*\" in\n    *api.github.com*) while [ \"$1\" != -o ]; do shift; done; printf '{\\n  \"tag_name\": \"%s\",\\n}' > \"$2\" ;;\n    *) exec {$this->curl()} \"$@\" ;;\nesac\n";
        foreach (['v0.9.0', 'v1.0.0-beta.2', 'v1.0.0'] as $latest) {
            $this->files->dumpFile($this->folder.'/bin/curl', str_replace('%s', $latest, $curl));
            chmod($this->folder.'/bin/curl', 0755);
            self::assertSame("You have the latest version, 1.0.0.\n", $this->install()->getOutput());
        }
        $this->release('v1.0.10', "#!/bin/sh\necho Ticket Runner 1.0.10\n");
        $this->files->dumpFile($this->folder.'/bin/curl', str_replace('%s', 'v1.0.10', $curl));
        self::assertStringContainsString('Installed Ticket Runner 1.0.10', $this->install()->getOutput());

        $this->release('v2.0.0-beta.1', "#!/bin/sh\necho Ticket Runner 2.0.0-beta.1\n");
        $this->release('v2.0.0', "#!/bin/sh\necho Ticket Runner 2.0.0\n");
        $this->install('--version', 'v2.0.0-beta.1');
        $this->files->dumpFile($this->folder.'/bin/curl', str_replace('%s', 'v2.0.0', $curl));
        self::assertStringContainsString('Installed Ticket Runner 2.0.0 ', $this->install()->getOutput());
    }

    public function testUninstallingKeepsYourData(): void
    {
        $this->install('--version', 'v1.0.0');
        $data = $this->home.'/.local/share/ticket-runner';
        foreach ([$data.'/ticket-runner.sqlite', $data.'/serve.lock', $this->home.'/.cache/ticket-runner/x/y'] as $file) {
            $this->files->dumpFile($file, 'x');
        }
        self::assertTrue($this->autostart('on')->isSuccessful());

        $lock = fopen($data.'/serve.lock', 'r');
        self::assertIsResource($lock);
        flock($lock, \LOCK_EX);
        self::assertStringContainsString('is running', $this->install('--uninstall')->getErrorOutput());
        self::assertFileExists($this->program);
        fclose($lock);

        $uninstall = $this->install('--uninstall');
        self::assertTrue($uninstall->isSuccessful(), $uninstall->getErrorOutput());
        self::assertFileDoesNotExist($this->program);
        self::assertFileDoesNotExist($this->home.'/.cache/ticket-runner');
        self::assertFileDoesNotExist($this->unit());
        self::assertStringContainsString('Your data is still in '.$data, $uninstall->getOutput());
        self::assertFileExists($data.'/ticket-runner.sqlite');

        $this->files->dumpFile($data.'/mine.txt', 'x');
        self::assertTrue($this->install('--uninstall', '--data')->isSuccessful());
        self::assertSame(['.', '..', 'mine.txt'], scandir($data));
        $this->files->remove($data.'/mine.txt');
        $this->install('--uninstall', '--data');
        self::assertDirectoryDoesNotExist($data);
    }

    public function testStartingAtLogin(): void
    {
        self::assertStringContainsString('does not start when you log in', $this->autostart()->getOutput());
        self::assertTrue($this->autostart('off')->isSuccessful());
        self::assertFileDoesNotExist($this->folder.'/systemctl.calls');

        self::assertTrue($this->autostart('on')->isSuccessful());
        self::assertSame(0600, fileperms($this->unit()) & 0777);
        $unit = (string) file_get_contents($this->unit());
        self::assertStringContainsString("\nExecStart=\"/opt/100%% \$\$mine/ticket-runner\" serve\n", $unit);
        self::assertStringContainsString("\nEnvironment=\"PATH={$this->folder}/bin:", $unit);
        self::assertStringContainsString("\nWantedBy=default.target\n", $unit);
        self::assertStringNotContainsString("\n ", $unit);
        self::assertStringContainsString('starts when you log in', $this->autostart()->getOutput());

        self::assertTrue($this->autostart('off')->isSuccessful());
        self::assertFileDoesNotExist($this->unit());
        self::assertSame("--user daemon-reload\n--user enable ticket-runner.service\n--user disable ticket-runner.service\n--user daemon-reload\n", file_get_contents($this->folder.'/systemctl.calls'));

        file_put_contents($this->folder.'/bin/systemctl', "#!/bin/sh\necho No bus. >&2\nexit 1\n");
        $failed = $this->autostart('on');
        self::assertSame(1, $failed->getExitCode());
        self::assertStringContainsString('No bus.', $failed->getOutput().$failed->getErrorOutput());
        self::assertFileDoesNotExist($this->unit());
    }

    private function curl(): string
    {
        return (string) new ExecutableFinder()->find('curl');
    }

    private function release(string $version, string $program): void
    {
        $folder = $this->folder.'/releases/'.$version;
        $this->files->dumpFile($folder.'/'.self::FILE, $program);
        $this->files->dumpFile($folder.'/'.self::FILE.'.sha256', hash('sha256', $program).'  '.self::FILE."\n");
    }

    private function failToInstall(string $version): string
    {
        $install = $this->install('--version', $version);
        self::assertSame(1, $install->getExitCode());
        self::assertStringContainsString('1.0.0', (string) file_get_contents($this->program));
        self::assertSame(['.', '..', 'ticket-runner'], scandir(\dirname($this->program)));

        return $install->getErrorOutput();
    }

    private function install(string ...$arguments): Process
    {
        return $this->execute([__DIR__.'/../../install.sh', ...array_values($arguments)]);
    }

    private function autostart(string ...$arguments): Process
    {
        return $this->execute([\PHP_BINARY, __DIR__.'/../../bin/console', 'autostart', ...array_values($arguments)]);
    }

    /**
     * @param list<string> $command
     */
    private function execute(array $command): Process
    {
        $process = new Process($command, env: [
            'APP_ENV' => 'test',
            'HOME' => $this->home,
            'PATH' => $this->folder.'/bin:'.getenv('PATH'),
            'TICKET_RUNNER_DOWNLOADS' => 'file://'.$this->folder.'/releases',
            'TICKET_RUNNER_PROGRAM' => '/opt/100% $mine/ticket-runner',
            'TICKET_RUNNER_DATA' => false, 'XDG_CONFIG_HOME' => false, 'XDG_DATA_HOME' => false, 'XDG_CACHE_HOME' => false,
        ]);
        $process->run();

        return $process;
    }

    private function unit(): string
    {
        return $this->home.'/.config/systemd/user/ticket-runner.service';
    }
}
