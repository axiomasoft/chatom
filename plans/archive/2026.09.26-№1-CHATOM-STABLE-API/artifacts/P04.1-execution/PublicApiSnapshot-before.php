<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use Chatom\Configuration\Config;
use Chatom\Facades\Chatom;
use FilesystemIterator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use RegexIterator;
use SplFileInfo;

/**
 * Registry-driven exporter for the P00/P01-approved public surface (P02.4).
 * Each top-level key maps to an inventory row owner documented in the snapshot finding.
 */
final class PublicApiSnapshot
{
    /**
     * @return array<string, mixed>
     */
    public static function collect(Application $app): array
    {
        $app->make(Kernel::class)->bootstrap();

        return [
            'contracts' => self::contracts(),
            'facade' => self::facade(),
            'exceptions' => self::exceptions(),
            'enums' => self::enums(),
            'packages' => self::packages(),
            'config' => self::configKeys($app),
            'routes' => self::routes($app),
            'commands' => self::commands($app),
            'publish_tags' => self::publishTags(),
            'middleware' => self::middlewareAliases($app),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function writeGoldenFile(array $payload, string $path): void
    {
        @mkdir(dirname($path), 0755, true);
        file_put_contents(
            $path,
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ".preg_replace('/[ \t]+$/m', '', var_export($payload, true)).";\n",
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private static function contracts(): array
    {
        $roots = self::moduleRoots('Contracts');

        $out = [];

        foreach ($roots as $root) {
            foreach (self::discoverTypes($root['dir'], $root['ns']) as $fqcn) {
                $out[$fqcn] = self::interfaceMethods($fqcn);
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function facade(): array
    {
        $doc = (new ReflectionClass(Chatom::class))->getDocComment() ?: '';
        preg_match_all('/@method\s+(.+)$/m', $doc, $matches);
        $methods = array_map(
            static fn (string $line): string => trim((string) preg_replace('/\s+/', ' ', $line)),
            $matches[1],
        );
        sort($methods);

        return $methods;
    }

    /**
     * @return array<string, string>
     */
    private static function exceptions(): array
    {
        $out = [];

        foreach (self::moduleRoots('Exceptions', forum: false) as $root) {
            foreach (self::discoverTypes($root['dir'], $root['ns']) as $fqcn) {
                $parent = (new ReflectionClass($fqcn))->getParentClass();
                $out[$fqcn] = $parent !== false ? $parent->getName() : '';
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * @return array<string, list<string|int>>
     */
    private static function enums(): array
    {
        $roots = self::moduleRoots('Enums');

        $out = [];

        foreach ($roots as $root) {
            foreach (self::discoverTypes($root['dir'], $root['ns']) as $fqcn) {
                if (! enum_exists($fqcn)) {
                    continue;
                }

                $reflection = new ReflectionEnum($fqcn);
                $cases = [];
                foreach ($reflection->getCases() as $case) {
                    $cases[] = $case->getBackingValue() ?? $case->name;
                }
                $out[$fqcn] = $cases;
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * @return list<array{name: string, provider: string}>
     */
    private static function packages(): array
    {
        $packages = [
            ['composer' => dirname(__DIR__, 3).'/packages/core/composer.json', 'provider' => 'Chatom\\ChatomServiceProvider'],
            ['composer' => dirname(__DIR__, 3).'/packages/full/composer.json', 'provider' => ''],
            ['composer' => dirname(__DIR__, 3).'/packages/webhooks/composer.json', 'provider' => 'Chatom\\Webhooks\\WebhooksServiceProvider'],
            ['composer' => dirname(__DIR__, 3).'/packages/broadcasting/composer.json', 'provider' => 'Chatom\\Broadcasting\\BroadcastingServiceProvider'],
            ['composer' => dirname(__DIR__, 3).'/packages/attachments/composer.json', 'provider' => 'Chatom\\Attachments\\AttachmentsServiceProvider'],
            ['composer' => dirname(__DIR__, 3).'/packages/presence/composer.json', 'provider' => 'Chatom\\Presence\\PresenceServiceProvider'],
            ['composer' => dirname(__DIR__, 3).'/packages/search/composer.json', 'provider' => 'Chatom\\Search\\SearchServiceProvider'],
            ['composer' => dirname(__DIR__, 3).'/packages/forum/composer.json', 'provider' => 'Chatom\\Forum\\ForumServiceProvider'],
            ['composer' => dirname(__DIR__, 3).'/packages/poll/composer.json', 'provider' => 'Chatom\\Poll\\PollServiceProvider'],
            ['composer' => dirname(__DIR__, 3).'/packages/voice-message/composer.json', 'provider' => 'Chatom\\VoiceMessage\\VoiceMessageServiceProvider'],
        ];

        $rows = [];

        foreach ($packages as $package) {
            /** @var array{name?: string} $json */
            $json = json_decode((string) file_get_contents($package['composer']), true, flags: JSON_THROW_ON_ERROR);
            $rows[] = [
                'name' => (string) ($json['name'] ?? ''),
                'provider' => $package['provider'],
            ];
        }

        usort($rows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private static function configKeys(Application $app): array
    {
        $flat = [];
        self::flattenConfig('chatom', $app['config']->get('chatom', []), $flat);
        ksort($flat);

        return $flat;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $out
     */
    private static function flattenConfig(string $prefix, array $node, array &$out): void
    {
        foreach ($node as $key => $value) {
            $path = $prefix.'.'.$key;

            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                self::flattenConfig($path, $value, $out);

                continue;
            }

            $out[$path] = $value;
        }
    }

    /**
     * @return list<array{name: string, method: string, uri: string}>
     */
    private static function routes(Application $app): array
    {
        $prefix = trim(Config::routePrefix(), '/');
        $rows = [];

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();

            if (! is_string($name) || ! str_starts_with($name, 'chatom.')) {
                continue;
            }

            $uri = $route->uri();

            if (! str_starts_with($uri, $prefix)) {
                continue;
            }

            $relative = substr($uri, strlen($prefix));
            $relative = ltrim($relative, '/');

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }

                $rows[] = [
                    'name' => $name,
                    'method' => $method,
                    'uri' => $relative,
                ];
            }
        }

        usort($rows, static function (array $a, array $b): int {
            return [$a['name'], $a['method'], $a['uri']] <=> [$b['name'], $b['method'], $b['uri']];
        });

        return $rows;
    }

    /**
     * @return list<array{name: string, signature: string}>
     */
    private static function commands(Application $app): array
    {
        $artisan = $app->make(Kernel::class);
        $rows = [];

        foreach ($artisan->all() as $command) {
            $name = $command->getName();

            if (! is_string($name) || ! str_starts_with($name, 'chatom')) {
                continue;
            }

            $rows[] = [
                'name' => $name,
                'signature' => (string) $command->getSynopsis(true),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * @return list<array{tag: string, path: string}>
     */
    private static function publishTags(): array
    {
        return [
            ['tag' => 'chatom-config', 'path' => 'config/chatom.php'],
            ['tag' => 'chatom-migrations', 'path' => 'database/migrations'],
        ];
    }

    /**
     * @return list<string>
     */
    private static function middlewareAliases(Application $app): array
    {
        /** @var Router $router */
        $router = $app->make('router');
        $aliases = $router->getMiddleware();
        $rows = [];

        foreach ($aliases as $alias => $class) {
            if ($alias === 'chatom.user') {
                $rows[] = $alias.' => '.$class;
            }
        }

        sort($rows);

        return $rows;
    }

    /**
     * Public type directories of the D21 feature modules: `<Module>/<kind>` in core and,
     * unless disabled, the forum package root and its sub-modules. `Internal` never matches.
     *
     * @return list<array{dir: string, ns: string}>
     */
    private static function moduleRoots(string $kind, bool $forum = true): array
    {
        $repo = dirname(__DIR__, 3);
        $sources = [
            ['src' => $repo.'/packages/core/src', 'ns' => 'Chatom'],
            ['src' => $repo.'/packages/attachments/src', 'ns' => 'Chatom\\Attachments'],
        ];

        if ($kind === 'Contracts') {
            $sources[] = ['src' => $repo.'/packages/webhooks/src', 'ns' => 'Chatom\\Webhooks'];
        }

        if ($forum) {
            $sources[] = ['src' => $repo.'/packages/forum/src', 'ns' => 'Chatom\\Forum'];
        }
        $roots = [];

        foreach ($sources as $source) {
            $dirs = array_merge(glob($source['src'].'/'.$kind, GLOB_ONLYDIR) ?: [], glob($source['src'].'/*/'.$kind, GLOB_ONLYDIR) ?: []);
            sort($dirs);

            foreach ($dirs as $dir) {
                $relative = substr($dir, strlen($source['src']) + 1);
                $roots[] = ['dir' => $dir, 'ns' => $source['ns'].'\\'.str_replace('/', '\\', $relative)];
            }
        }

        return $roots;
    }

    /**
     * @return list<class-string>
     */
    private static function discoverTypes(string $dir, string $namespaceRoot): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        /** @var RegexIterator<int, SplFileInfo> $files */
        $files = new RegexIterator(
            new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)),
            '/\.php$/',
        );

        $fqcns = [];

        foreach ($files as $file) {
            $relative = substr(str_replace($dir.'/', '', $file->getPathname()), 0, -4);
            $fqcn = $namespaceRoot.'\\'.str_replace('/', '\\', $relative);

            if (! interface_exists($fqcn) && ! enum_exists($fqcn) && ! class_exists($fqcn)) {
                continue;
            }

            $reflection = new ReflectionClass($fqcn);
            $doc = $reflection->getDocComment();

            if ($doc !== false && str_contains($doc, '@internal')) {
                continue;
            }

            if ($reflection->isTrait()) {
                continue;
            }

            $fqcns[] = $fqcn;
        }

        sort($fqcns);

        return array_values(array_unique($fqcns));
    }

    /**
     * @return list<string>
     */
    private static function interfaceMethods(string $fqcn): array
    {
        $reflection = new ReflectionClass($fqcn);
        $lines = [];

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $fqcn) {
                continue;
            }

            $doc = $method->getDocComment();

            if ($doc !== false && str_contains($doc, '@internal')) {
                continue;
            }

            $lines[] = self::methodSignature($method);
        }

        sort($lines);

        return $lines;
    }

    private static function methodSignature(ReflectionMethod $method): string
    {
        $params = [];

        foreach ($method->getParameters() as $param) {
            $piece = ReflectionTypeCanonicalizer::type($param->getType());
            $piece .= ' ';
            $piece .= $param->isPassedByReference() ? '&' : '';
            $piece .= $param->isVariadic() ? '...' : '';
            $piece .= '$'.$param->getName();

            if ($param->isDefaultValueAvailable()) {
                if ($param->isDefaultValueConstant()) {
                    $piece .= ' = '.(string) $param->getDefaultValueConstantName();
                } else {
                    $piece .= ' = '.ReflectionTypeCanonicalizer::defaultValue($param->getDefaultValue());
                }
            }

            $params[] = trim($piece);
        }

        $return = ReflectionTypeCanonicalizer::type($method->getReturnType());

        // PHP 8.5 resolves interface self returns to the declaring interface;
        // PHP 8.4 reports self. Both describe the same public return contract.
        if ($method->getDeclaringClass()->isInterface() && $return === '\\'.$method->getDeclaringClass()->getName()) {
            $return = '\\self';
        }

        return $method->getName().'('.implode(', ', $params).')'.($return !== '' ? ': '.$return : '');
    }
}
