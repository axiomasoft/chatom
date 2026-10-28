<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

/**
 * One detector for feature-manifest dependency ownership. It reads the package's
 * composer.json and its own sources. Testkit is a runner metapackage, not a feature.
 */
final class FeatureDependencyOwnership
{
    /** @var list<string> */
    private const array SKIP = ['testkit'];

    /**
     * @param  array<string, array{manifest?: array<string, mixed>, sources?: list<string>}>  $overrides
     * @return list<string>
     */
    public static function problems(string $root, array $overrides = []): array
    {
        $problems = [];

        foreach (glob($root.'/packages/*/composer.json') ?: [] as $path) {
            $slug = basename(dirname($path));

            if (in_array($slug, self::SKIP, true)) {
                continue;
            }

            $override = $overrides[$slug] ?? [];
            $manifest = is_array($override['manifest'] ?? null)
                ? $override['manifest']
                : json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $sources = self::sources($root.'/packages/'.$slug);

            foreach ($override['sources'] ?? [] as $extra) {
                $sources .= "\n".$extra;
            }

            foreach ($manifest['repositories'] ?? [] as $repository) {
                if (! is_array($repository)) {
                    continue;
                }

                $url = (string) ($repository['url'] ?? '');

                if (($repository['type'] ?? '') === 'path' && str_contains($url, 'packages/')) {
                    $problems[] = $slug.' path-imports the monorepo';
                }
            }

            foreach ($manifest['require'] ?? [] as $package => $constraint) {
                unset($constraint);

                if (! is_string($package) || self::used($package, $sources)) {
                    continue;
                }

                $problems[] = $slug.' requires unused '.$package;
            }
        }

        sort($problems);

        return $problems;
    }

    private static function sources(string $packageRoot): string
    {
        $chunks = [];

        foreach (['src', 'config', 'resources', 'routes'] as $directory) {
            $root = $packageRoot.'/'.$directory;

            if (! is_dir($root)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                    $chunks[] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        return implode("\n", $chunks);
    }

    private static function used(string $package, string $sources): bool
    {
        if ($package === 'php') {
            return true;
        }

        foreach (self::tokens($package) as $token) {
            if (str_contains($sources, $token)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function tokens(string $package): array
    {
        if (str_starts_with($package, 'ext-')) {
            $name = substr($package, 4);

            return match ($name) {
                'curl' => ['CURLOPT_', "'curl'", '"curl"'],
                'fileinfo' => ['finfo', 'FILEINFO_'],
                'filter' => ['filter_var', 'FILTER_'],
                'ctype' => ['ctype_'],
                'mbstring' => ['mb_'],
                'pdo' => ['PDO'],
                'pcntl' => ['pcntl_'],
                'redis' => ["extension_loaded('redis')", 'new \\Redis', 'ext-redis'],
                default => ['ext-'.$name],
            };
        }

        return match ($package) {
            'laravel/framework' => ['Illuminate\\Foundation\\'],
            'nesbot/carbon' => ['Carbon\\'],
            'ramsey/uuid' => ['Ramsey\\Uuid\\'],
            'opis/json-schema' => ['Opis\\JsonSchema\\'],
            'predis/predis' => ['Predis\\'],
            'axiomasoft/chatom' => ['Chatom\\'],
            'illuminate/collections' => ['Illuminate\\Support\\Collection', 'Illuminate\\Support\\LazyCollection', 'Illuminate\\Collections\\'],
            'illuminate/support' => ['Illuminate\\Support\\ServiceProvider', 'Illuminate\\Support\\Facades\\', 'Illuminate\\Support\\Arr', 'Illuminate\\Support\\Str'],
            default => self::namespaceTokens($package),
        };
    }

    /** @return list<string> */
    private static function namespaceTokens(string $package): array
    {
        if (str_starts_with($package, 'illuminate/')) {
            return ['Illuminate\\'.self::studly(substr($package, strlen('illuminate/'))).'\\'];
        }

        if (str_starts_with($package, 'symfony/')) {
            return ['Symfony\\Component\\'.self::studly(substr($package, strlen('symfony/'))).'\\'];
        }

        return [$package];
    }

    private static function studly(string $value): string
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $value)));
    }
}
