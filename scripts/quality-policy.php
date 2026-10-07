<?php

declare(strict_types=1);

use Nette\Neon\Neon;

require dirname(__DIR__).'/vendor/autoload.php';

/** @return list<string> */
function qualitySourceRoots(string $root): array
{
    $roots = [];
    foreach (glob($root.'/packages/*/composer.json') ?: [] as $manifest) {
        $package = dirname($manifest);
        $data = json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
        foreach ($data['autoload']['psr-4'] ?? [] as $paths) {
            foreach ((array) $paths as $path) {
                if (rtrim($path, '/') === 'src') {
                    if (! is_dir($package.'/src')) {
                        throw new RuntimeException('POLICY_SOURCE_ROOT '.$package.'/src: missing directory');
                    }
                    $roots[] = $package.'/src';
                }
            }
        }
    }

    if ($roots === []) {
        throw new RuntimeException('POLICY_SOURCE_ROOT '.$root.'/packages: no source owners');
    }
    $roots[] = $root.'/bench/src';

    return array_values(array_unique($roots));
}

function qualityAbsolutePath(string $base, string $path): string
{
    if (str_contains($path, '%')) {
        throw new RuntimeException('POLICY_PATH '.$path.': use explicit relative or absolute paths');
    }
    $absolute = str_starts_with($path, '/') ? $path : $base.'/'.$path;
    $parts = [];
    foreach (explode('/', $absolute) as $part) {
        if ($part === '..') {
            array_pop($parts);
        } elseif ($part !== '' && $part !== '.') {
            $parts[] = $part;
        }
    }

    return '/'.implode('/', $parts);
}

/**
 * Only installed extension configurations are trusted; project includes are
 * walked individually so a later override cannot hide a suppression.
 *
 * @param  list<string>  $roots
 * @param  list<string>  $stack
 * @return array{parameters: array<string, mixed>, paths: list<string>, extensions: list<string>}
 */
function qualityReadConfig(string $file, string $root, array $roots, array $stack = []): array
{
    $file = qualityAbsolutePath($root, $file);
    $identity = realpath($file) ?: $file;

    if (in_array($identity, $stack, true)) {
        throw new RuntimeException('POLICY_INCLUDE '.$file.': include cycle');
    }

    if (! is_file($file)) {
        throw new RuntimeException('POLICY_INCLUDE '.$file.': missing config');
    }
    $stack[] = $identity;
    $config = Neon::decode(file_get_contents($file));

    if (! is_array($config)) {
        throw new RuntimeException('POLICY_CONFIG '.$file.': expected NEON mapping');
    }
    $result = ['parameters' => [], 'paths' => [], 'extensions' => []];
    $trusted = [
        $root.'/vendor/larastan/larastan/extension.neon',
        $root.'/vendor/phpstan/phpstan-strict-rules/rules.neon',
        $root.'/vendor/phpstan/phpstan-deprecation-rules/rules.neon',
    ];
    foreach ($config['includes'] ?? [] as $include) {
        if (! is_string($include)) {
            throw new RuntimeException('POLICY_INCLUDE '.$file.': nonliteral include');
        }

        if ($include === 'phar://phpstan.phar/conf/bleedingEdge.neon') {
            $result['extensions'][] = $include;

            continue;
        }
        $included = qualityAbsolutePath(dirname($file), $include);

        if (in_array($included, $trusted, true)) {
            if (! is_file($included)) {
                throw new RuntimeException('POLICY_INCLUDE '.$included.': missing extension');
            }
            $result['extensions'][] = $included;

            continue;
        }
        $child = qualityReadConfig($included, $root, $roots, $stack);
        $result['parameters'] = array_replace_recursive($result['parameters'], $child['parameters']);
        $result['paths'] = array_merge($result['paths'], $child['paths']);
        $result['extensions'] = array_merge($result['extensions'], $child['extensions']);
    }
    $parameters = $config['parameters'] ?? [];

    foreach (array_keys($parameters) as $key) {
        if (str_ends_with($key, '!')) {
            throw new RuntimeException('POLICY_RULES '.$file.': replacement parameter '.$key);
        }
    }

    if (($parameters['ignoreErrors'] ?? []) !== []) {
        throw new RuntimeException('POLICY_IGNORE '.$file.': user ignoreErrors');
    }
    $exclusions = $parameters['excludePaths'] ?? [];
    $patterns = new RecursiveIteratorIterator(new RecursiveArrayIterator($exclusions));
    foreach ($patterns as $pattern) {
        if (! is_string($pattern)) {
            throw new RuntimeException('POLICY_EXCLUDE '.$file.': nonliteral exclusion');
        }
        $pattern = qualityAbsolutePath(dirname($file), $pattern);
        foreach ($roots as $source) {
            $candidates = [$source, $source.'/Probe.php'];

            if (is_dir($source)) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $entry) {
                    $candidates[] = $entry->getPathname();
                }
            }
            foreach ($candidates as $candidate) {
                if (fnmatch($pattern, $candidate) || str_starts_with($candidate.'/', rtrim($pattern, '/').'/')
                    || str_starts_with($pattern, $source.'/')) {
                    throw new RuntimeException('POLICY_EXCLUDE '.$file.': product source '.$pattern);
                }
            }
        }
    }
    foreach ($parameters['paths'] ?? [] as $path) {
        $result['paths'][] = qualityAbsolutePath(dirname($file), $path);
    }

    if (($parameters['customRulesetUsed'] ?? false) !== false
        || array_key_exists('rules', $config)
        || array_key_exists('strictRules', $parameters)) {
        throw new RuntimeException('POLICY_RULES '.$file.': overridden ruleset');
    }
    foreach (['level', 'checkModelProperties', 'checkPhpDocMissingReturn', 'checkUninitializedProperties', 'reportUnmatchedIgnoredErrors'] as $key) {
        if (array_key_exists($key, $parameters) && $parameters[$key] !== ($key === 'level' ? 'max' : true)) {
            throw new RuntimeException('POLICY_'.($key === 'level' ? 'LEVEL' : 'RULES').' '.$file.': '.$key);
        }
    }
    $result['parameters'] = array_replace_recursive($result['parameters'], $parameters);

    return $result;
}

function qualityStrictPolicy(string $root, bool $final): void
{
    if ($final) {
        $baseline = $root.'/phpstan-baseline.neon';

        if (! is_file($baseline)) {
            throw new RuntimeException('POLICY_BASELINE '.$baseline.': missing baseline');
        }
        $data = Neon::decode(file_get_contents($baseline));

        if (($data['parameters']['ignoreErrors'] ?? null) !== []) {
            throw new RuntimeException('POLICY_BASELINE '.$baseline.': expected empty ignoreErrors');
        }
    }

    $roots = qualitySourceRoots($root);
    $file = $root.($final ? '/phpstan.neon' : '/phpstan.strict.neon');
    $config = qualityReadConfig($file, $root, $roots);
    foreach (['level', 'checkModelProperties', 'checkPhpDocMissingReturn', 'checkUninitializedProperties', 'reportUnmatchedIgnoredErrors'] as $key) {
        if (($config['parameters'][$key] ?? null) !== ($key === 'level' ? 'max' : true)) {
            throw new RuntimeException('POLICY_'.($key === 'level' ? 'LEVEL' : 'RULES').' '.$file.': '.$key);
        }
    }
    foreach (['vendor/larastan/larastan/extension.neon', 'vendor/phpstan/phpstan-strict-rules/rules.neon', 'vendor/phpstan/phpstan-deprecation-rules/rules.neon', 'phar://phpstan.phar/conf/bleedingEdge.neon'] as $extension) {
        $path = str_starts_with($extension, 'phar://') ? $extension : $root.'/'.$extension;

        if (! in_array($path, $config['extensions'], true)) {
            throw new RuntimeException('POLICY_RULES '.$file.': missing '.$extension);
        }
    }
    foreach ($roots as $source) {
        if (! is_dir($source) || ! in_array($source, $config['paths'], true)) {
            throw new RuntimeException('POLICY_SOURCE_ROOT '.$file.': '.$source);
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $entry) {
            if (! $entry->isFile() || $entry->getExtension() !== 'php') {
                continue;
            }
            foreach (token_get_all(file_get_contents($entry->getPathname())) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
                    && preg_match('/@phpstan-ignore(?:-line|-next-line)?\b/', $token[1])) {
                    throw new RuntimeException('POLICY_SUPPRESSION '.$entry->getPathname().':'.$token[2]);
                }
            }
        }
    }

}

try {
    $options = getopt('', ['mode:', 'root:', 'final']);
    $root = realpath($options['root'] ?? dirname(__DIR__));
    $mode = $options['mode'] ?? 'strict';

    if ($root === false || ! in_array($mode, ['strict', 'public-types', 'hygiene', 'all'], true)) {
        throw new InvalidArgumentException('Usage: quality-policy.php --mode=strict|public-types|hygiene|all [--root=path] [--final]');
    }

    if ($mode === 'strict' || $mode === 'all') {
        qualityStrictPolicy($root, isset($options['final']));
    }

    if ($mode !== 'strict') {
        throw new RuntimeException('POLICY_MODE '.$mode.': mode awaits its owning implementation item');
    }
    fwrite(STDOUT, 'OK quality policy mode='.$mode.(isset($options['final']) ? ' final' : '').PHP_EOL);
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
