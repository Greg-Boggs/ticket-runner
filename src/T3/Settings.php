<?php

declare(strict_types=1);

namespace App\T3;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads T3's own settings file, for the two settings that matter here. No t3 command shows them.
 *
 * The file can change without notice, so null means that it is not known.
 */
final readonly class Settings
{
    public function __construct(
        private T3 $t3,
        #[Autowire('%env(default::T3CODE_HOME)%')]
        private ?string $t3Folder = null,
    ) {
    }

    /**
     * What agents may do without asking, in a new thread of a project.
     */
    public function permissionMode(string $folder): ?PermissionMode
    {
        $settings = $this->read();
        if (null === $settings) {
            return null;
        }
        $mode = $settings['defaultRuntimeMode'] ?? PermissionMode::FullAccess->value;
        $overrides = array_filter(array_map(static fn (mixed $of): mixed => \is_array($of) ? $of['defaultRuntimeMode'] ?? null : null, \is_array($settings['projectSettingsOverrides'] ?? null) ? $settings['projectSettingsOverrides'] : []));
        if ([] !== $overrides) {
            try {
                $project = $this->t3->projectId($folder);
            } catch (T3Exception) {
                $project = null;
            }
            if (null === $project) {
                // One of them can be for this project.
                return null;
            }
            $mode = $overrides[$project] ?? $mode;
        }

        return \is_string($mode) ? PermissionMode::tryFrom($mode) : null;
    }

    public function resumesAfterLimits(): ?bool
    {
        $settings = $this->read();

        return null === $settings ? null : true === ($settings['autoResumeLimitedThreads'] ?? false);
    }

    /**
     * @return array<mixed>|null
     */
    private function read(): ?array
    {
        $path = ($this->t3Folder ?: getenv('HOME').'/.t3').'/userdata/settings.json';
        $settings = is_file($path) && is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;

        return \is_array($settings) ? $settings : null;
    }
}
