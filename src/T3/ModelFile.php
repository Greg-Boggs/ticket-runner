<?php

declare(strict_types=1);

namespace App\T3;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads the names of agents and models from a file that T3 keeps for itself. No t3 command lists them.
 *
 * The file can change without notice, and it also names models that you do not have. So T3 is asked about each one.
 */
final readonly class ModelFile
{
    public function __construct(
        #[Autowire('%env(default::T3CODE_HOME)%')]
        private ?string $t3Folder = null,
    ) {
    }

    /**
     * Changes when the file does. Null means that there is none.
     */
    public function version(): ?string
    {
        $path = $this->path();

        return is_file($path) ? (hash_file('xxh128', $path) ?: null) : null;
    }

    /**
     * @return array<string, array{first: string, models: list<array{model: string, name: string, isOlder: bool}>}> by agent. Empty if the file cannot be understood
     */
    public function agents(): array
    {
        $path = $this->path();
        $data = is_file($path) && is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
        $agents = [];
        foreach (self::list(self::list($data, 'manifest'), 'providers') as $agent => $provider) {
            $models = [];
            foreach (self::list($provider, 'models') as $model) {
                if (\is_array($model) && \is_string($model['slug'] ?? null) && '' !== $model['slug']) {
                    $models[] = [
                        'model' => $model['slug'],
                        'name' => \is_string($model['name'] ?? null) ? $model['name'] : $model['slug'],
                        'isOlder' => 'current' !== ($model['status'] ?? 'current'),
                    ];
                }
            }
            if ([] !== $models) {
                $first = self::list($provider, 'defaults')['chat'] ?? null;
                $agents[(string) $agent] = ['first' => \is_string($first) ? $first : $models[0]['model'], 'models' => $models];
            }
        }

        return $agents;
    }

    private function path(): string
    {
        return ($this->t3Folder ?: getenv('HOME').'/.t3').'/userdata/model-manifest.json';
    }

    /**
     * @return array<mixed>
     */
    private static function list(mixed $data, string $name): array
    {
        return \is_array($data) && \is_array($data[$name] ?? null) ? $data[$name] : [];
    }
}
