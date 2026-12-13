<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use Composer\Semver\Semver;
use FilesystemIterator;
use OutOfBoundsException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionException;
use ReflectionExtension;
use ReflectionFunction;

/**
 * One detector for feature-manifest dependency ownership. It reads the package's
 * composer.json and its own sources. Testkit is a runner metapackage, not a feature.
 */
final class FeatureDependencyOwnership
{
    /** @var list<string> */
    private const array SKIP = ['testkit'];

    /**
     * Exact necessity witnesses, separate from the coarse import scan below.
     * A use statement, comment or same-owner class is never a witness. Laravel
     * replaces Illuminate packages, so check the component's physical owner too.
     *
     * @param  array<string, mixed>|null  $inventory
     * @param  array<string, string>  $overlay  repository-relative source replacements
     * @return list<string>
     */
    public static function inventoryProblems(string $root, ?array $inventory = null, array $overlay = []): array
    {
        $inventory ??= json_decode((string) file_get_contents($root.'/tests/Fixtures/Architecture/dependency-necessity.json'), true, flags: JSON_THROW_ON_ERROR);
        $problems = [];
        $packages = $inventory['packages'] ?? [];
        $seen = [];

        if (($inventory['excluded_packages'] ?? []) !== ['testkit' => 'Development runner metapackage; no production feature runtime. Its harness dependencies are qualified separately by the consumer suites.']) {
            $problems[] = 'dependency inventory requires the explicit testkit exclusion contract';
        }
        foreach (glob($root.'/packages/*/composer.json') ?: [] as $manifestPath) {
            $slug = basename(dirname($manifestPath));

            if (in_array($slug, self::SKIP, true)) {
                continue;
            }
            $seen[] = $slug;
            $relative = 'packages/'.$slug.'/composer.json';
            $manifest = json_decode($overlay[$relative] ?? (string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
            $entries = $packages[$slug] ?? [];
            foreach (array_diff(array_keys($entries), array_keys($manifest['require'])) as $dependency) {
                $problems[] = $slug.' stale dependency witness '.$dependency;
            }
            foreach ($manifest['require'] as $dependency => $constraint) {
                $entry = $entries[$dependency] ?? null;
                $label = $slug.' '.$dependency;

                if (! is_array($entry)) {
                    $problems[] = $label.' missing necessity witness';

                    continue;
                }

                if (($entry['constraint'] ?? null) !== $constraint) {
                    $problems[] = $label.' stale constraint';
                }

                if ($dependency === 'php') {
                    if (($entry['kind'] ?? null) !== 'platform' || ($entry['path'] ?? null) !== $relative
                        || ! Semver::satisfies(PHP_VERSION, $constraint)) {
                        $problems[] = $label.' invalid supported runtime contract';
                    }

                    continue;
                }
                $path = $entry['path'] ?? '';

                if (! preg_match('#^packages/'.preg_quote($slug, '#').'/(src|config|routes|resources)/.+\.php$#D', $path)
                    || ! is_file($root.'/'.$path)) {
                    $problems[] = $label.' witness is not owned production PHP';

                    continue;
                }
                $references = self::references($overlay[$path] ?? (string) file_get_contents($root.'/'.$path));

                if (! in_array([$entry['kind'] ?? '', $entry['symbol'] ?? ''], $references, true)) {
                    $problems[] = $label.' missing executable or typed contract reference '.$path;

                    continue;
                }

                try {
                    $owned = self::ownsSymbol($dependency, $entry['symbol'], $entry['kind']);
                } catch (ReflectionException|OutOfBoundsException) {
                    $owned = false;
                }

                if (! $owned) {
                    $problems[] = $label.' symbol belongs to another dependency';
                }
            }
        }
        foreach (array_diff(array_keys($packages), $seen) as $slug) {
            $problems[] = $slug.' stale package inventory';
        }
        sort($problems);

        return $problems;
    }

    /** @return list<array{string, string}> */
    private static function references(string $source): array
    {
        static $cache = [];
        $hash = hash('sha256', $source);

        if (isset($cache[$hash])) {
            return $cache[$hash];
        }
        $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];
        $ast = (new NodeTraverser(new NameResolver))->traverse($ast);
        $references = [];
        $visit = static function (mixed $node) use (&$visit, &$references): void {
            if (is_array($node)) {
                foreach ($node as $child) {
                    $visit($child);
                }

                return;
            }

            if (! $node instanceof Node) {
                return;
            }
            $names = [];
            $kind = '';

            if ($node instanceof Node\Expr\New_ || $node instanceof Node\Expr\StaticCall) {
                $names = [$node->class];
                $kind = $node instanceof Node\Expr\New_ ? 'new' : 'static';
            } elseif ($node instanceof Node\Stmt\Class_) {
                $names = array_filter([$node->extends, ...$node->implements]);
                $kind = 'inheritance';
            } elseif ($node instanceof Node\Stmt\TraitUse) {
                $names = $node->traits;
                $kind = 'trait';
            } elseif ($node instanceof Node\Param || $node instanceof Node\Stmt\Property) {
                $names = [$node->type];
                $kind = 'type';
            } elseif ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Expr\Closure) {
                $names = [$node->returnType];
                $kind = 'return';
            } elseif ($node instanceof Node\Expr\ClassConstFetch) {
                $names = [$node->class];
                $kind = 'class-constant';
            } elseif ($node instanceof Node\Expr\Instanceof_) {
                $names = [$node->class];
                $kind = 'instanceof';
            } elseif ($node instanceof Node\Attribute) {
                $names = [$node->name];
                $kind = 'attribute';
            } elseif ($node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\ConstFetch) {
                $names = [$node->name];
                $kind = $node instanceof Node\Expr\FuncCall ? 'function' : 'constant';
            }
            foreach ($names as $name) {
                if ($name instanceof Node\Name) {
                    $references[] = [$kind, $name->toString()];
                }
            }
            foreach ($node->getSubNodeNames() as $key) {
                $visit($node->{$key});
            }
        };
        $visit($ast);

        return $cache[$hash] = $references;
    }

    /**
     * Install path from this workspace's own vendor/composer/installed.php. InstalledVersions::getInstallPath() walks
     * every registered class loader, so a loader another test registers in the same process (Rector's nested vendor,
     * pulled in by any Rector\\ class lookup) can answer first with its own, different package copy.
     */
    private static function installPath(string $dependency): ?string
    {
        /** @var array{versions: array<string, array{install_path?: string}>} $installed */
        static $installed = null;
        $installed ??= require dirname(__DIR__, 3).'/vendor/composer/installed.php';
        $path = $installed['versions'][$dependency]['install_path'] ?? null;

        return is_string($path) ? $path : null;
    }

    private static function ownsSymbol(string $dependency, string $symbol, string $kind): bool
    {
        if (str_starts_with($dependency, 'ext-')) {
            $extension = substr($dependency, 4);

            if (! extension_loaded($extension)) {
                return false;
            }

            if ($kind === 'constant') {
                return array_key_exists($symbol, (new ReflectionExtension($extension))->getConstants());
            }
            $reflection = $kind === 'function' ? new ReflectionFunction($symbol) : new ReflectionClass($symbol);

            return $reflection->getExtensionName() === $extension;
        }
        $reflection = new ReflectionClass($symbol);
        $install = self::installPath($dependency);

        if ($install === null && str_starts_with($dependency, 'illuminate/')) {
            $component = self::studly(substr($dependency, strlen('illuminate/')));
            $framework = self::installPath('laravel/framework');
            $install = $framework === null ? null : $framework.'/src/Illuminate/'.$component;
        }
        $path = $reflection->getFileName();

        return $install !== null && $path !== false && realpath($install) !== false
            && str_starts_with((string) realpath($path), realpath($install).DIRECTORY_SEPARATOR);
    }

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

                if (($repository['type'] ?? '') === 'path' && str_contains($url, 'packages/') && ! str_contains($url, 'packman/packages/')) {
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

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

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
            'axiomasoft/packman' => ['Packman\\Attributes\\', 'Packman\\Config\\', 'Packman\\Doctor\\', 'Packman\\Errors\\', 'Packman\\Extensions\\', 'Packman\\Foundation\\'],
            'axiomasoft/packman-panels' => ['Packman\\Panels\\'],
            'axiomasoft/packman-plugins' => ['Packman\\Plugins\\'],
            'axiomasoft/packman-schema' => ['Packman\\Schema\\'],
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
