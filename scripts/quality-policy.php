<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiSurface;
use Nette\Neon\Neon;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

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
 * Only installed PHPStan rule configurations are trusted; project includes are
 * walked individually so a later override cannot hide a suppression.
 *
 * @param  list<string>  $roots
 * @param  list<string>  $stack
 * @return array{parameters: array<string, mixed>, paths: list<string>, ruleConfigs: list<string>}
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
    $result = ['parameters' => [], 'paths' => [], 'ruleConfigs' => []];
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
            $result['ruleConfigs'][] = $include;

            continue;
        }
        $included = qualityAbsolutePath(dirname($file), $include);

        if (in_array($included, $trusted, true)) {
            if (! is_file($included)) {
                throw new RuntimeException('POLICY_INCLUDE '.$included.': missing extension');
            }
            $result['ruleConfigs'][] = $included;

            continue;
        }
        $child = qualityReadConfig($included, $root, $roots, $stack);
        $result['parameters'] = array_replace_recursive($result['parameters'], $child['parameters']);
        $result['paths'] = array_merge($result['paths'], $child['paths']);
        $result['ruleConfigs'] = array_merge($result['ruleConfigs'], $child['ruleConfigs']);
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
    foreach (['vendor/larastan/larastan/extension.neon', 'vendor/phpstan/phpstan-strict-rules/rules.neon', 'vendor/phpstan/phpstan-deprecation-rules/rules.neon', 'phar://phpstan.phar/conf/bleedingEdge.neon'] as $ruleConfig) {
        $path = str_starts_with($ruleConfig, 'phar://') ? $ruleConfig : $root.'/'.$ruleConfig;

        if (! in_array($path, $config['ruleConfigs'], true)) {
            throw new RuntimeException('POLICY_RULES '.$file.': missing '.$ruleConfig);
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

/** @return array<string, array{reason: string, test: string}> */
function qualityMixedCatalog(string $root): array
{
    $file = $root.'/tests/Arch/quality-policy.json';

    if (! is_file($file)) {
        throw new RuntimeException('POLICY_MIXED '.$file.': missing exact exception catalog');
    }
    $data = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $members = $data['members'] ?? null;

    if (! is_array($members) || array_diff(array_keys($data), ['members', 'nonfinal']) !== []) {
        throw new RuntimeException('POLICY_MIXED '.$file.': expected a members map and optional nonfinal map');
    }
    foreach ($members as $key => $entry) {
        if (! is_string($key) || ! preg_match('/^Chatom\\\\[A-Za-z0-9_\\\\]+::(?:[A-Za-z_][A-Za-z0-9_]*#(?:return|param:[A-Za-z_][A-Za-z0-9_]*)|\$[A-Za-z_][A-Za-z0-9_]*)$/', $key)
            || ! is_array($entry) || array_keys($entry) !== ['reason', 'test']
            || ! is_string($entry['reason']) || trim($entry['reason']) === ''
            || ! is_string($entry['test']) || ! preg_match('#^(?:tests|packages/[^/]+/tests)/.+\.php$#', $entry['test'])
            || ! is_file($root.'/'.$entry['test'])) {
            throw new RuntimeException('POLICY_MIXED '.$file.': malformed, broad, or undocumented member '.$key);
        }
    }
    ksort($members);

    return $members;
}

/** @return array{type: string, unbounded: bool}|null */
function qualityDocTag(string $doc, string $tag, ?string $variable = null): ?array
{
    if (! preg_match_all('/@'.preg_quote($tag, '/').'\\s+([^\\r\\n*]+)/', $doc, $matches)) {
        return null;
    }
    foreach ($matches[1] as $line) {
        $line = trim($line);

        if ($variable !== null) {
            if (! preg_match('/^(.*?)\\s+\\$'.preg_quote($variable, '/').'(?:\\s|$)/', $line, $variableMatch)) {
                continue;
            }
            $type = trim($variableMatch[1]);
        } else {
            $type = '';
            $depth = 0;
            foreach (str_split($line) as $character) {
                if (ctype_space($character) && $depth === 0) {
                    break;
                }
                $type .= $character;

                if (in_array($character, ['<', '{', '('], true)) {
                    $depth++;
                } elseif (in_array($character, ['>', '}', ')'], true)) {
                    $depth--;
                }
            }
        }

        return ['type' => $type, 'unbounded' => qualityHasUnboundedMixedType($type)];
    }

    return null;
}

function qualityNativeMixed(?ReflectionType $type): bool
{
    return $type instanceof ReflectionNamedType && strtolower($type->getName()) === 'mixed';
}

function qualityPublicTypesPolicy(string $root): void
{
    require_once $root.'/tests/Arch/Support/ApiSurface.php';
    $surface = ApiSurface::fromRoot($root);
    $catalog = qualityMixedCatalog($root);
    $actual = [];
    $violations = [];

    foreach ($surface->types() as $class => $owner) {
        if ($surface->classify($class)['layer'] === 'none') {
            continue;
        }
        $reflection = new ReflectionClass($class);

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED) as $method) {
            if ($method->getDeclaringClass()->getName() !== $class || $method->getFileName() !== $owner['file']) {
                continue;
            }
            $methodName = $method->getName();
            $doc = $method->getDocComment() ?: '';
            $returnKey = $class.'::'.$methodName.'#return';

            $returnDoc = qualityDocTag($doc, 'return');

            if (! $method->isConstructor() && ! $method->isDestructor() && ! str_starts_with($methodName, '__')
                && ! $method->hasReturnType() && $returnDoc === null) {
                $violations[] = 'POLICY_TYPE '.$returnKey.': missing native or PHPDoc return type';
            }

            if ($method->hasReturnType() && $method->getReturnType() instanceof ReflectionNamedType
                && strtolower($method->getReturnType()->getName()) === 'mixed') {
                $actual[$returnKey] = true;
            }

            if ($returnDoc !== null && $returnDoc['unbounded']) {
                $actual[$returnKey] = true;
            }

            if (! $method->isConstructor() && ! $method->isDestructor() && ! str_starts_with($methodName, '__')
                && qualityNativeMixed($method->getReturnType())
                && ($returnDoc === null || $returnDoc['unbounded']) && ! isset($catalog[$returnKey])) {
                $violations[] = 'POLICY_TYPE '.$returnKey.': native mixed requires a bounded PHPDoc return type';
            }
            foreach ($method->getParameters() as $parameter) {
                $key = $class.'::'.$methodName.'#param:'.$parameter->getName();
                $parameterDoc = qualityDocTag($doc, 'param', $parameter->getName());

                if (! str_starts_with($methodName, '__') && ! $parameter->hasType() && $parameterDoc === null) {
                    $violations[] = 'POLICY_TYPE '.$key.': missing native or PHPDoc parameter type';
                }

                if (! str_starts_with($methodName, '__') && qualityNativeMixed($parameter->getType())
                    && ($parameterDoc === null || $parameterDoc['unbounded']) && ! isset($catalog[$key])) {
                    $violations[] = 'POLICY_TYPE '.$key.': native mixed requires a bounded PHPDoc parameter type';
                }

                if (($parameter->hasType() && $parameter->getType() instanceof ReflectionNamedType
                        && strtolower($parameter->getType()->getName()) === 'mixed')
                    || ($parameterDoc !== null && qualityHasUnboundedMixedType($parameterDoc['type']))) {
                    $actual[$key] = true;
                }
            }
        }

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC | ReflectionProperty::IS_PROTECTED) as $property) {
            if ($property->getDeclaringClass()->getName() !== $class || $property->getDeclaringClass()->getFileName() !== $owner['file']) {
                continue;
            }
            $key = $class.'::$'.$property->getName();
            $doc = $property->getDocComment() ?: '';
            $propertyDoc = qualityDocTag($doc, 'var');

            // Laravel model properties can be inherited untyped extension points.
            if (qualityNativeMixed($property->getType()) && ($propertyDoc === null || $propertyDoc['unbounded'])
                && ! isset($catalog[$key])) {
                $violations[] = 'POLICY_TYPE '.$key.': native mixed requires a bounded PHPDoc property type';
            }

            if (($property->hasType() && $property->getType() instanceof ReflectionNamedType
                    && strtolower($property->getType()->getName()) === 'mixed')
                || ($propertyDoc !== null && qualityHasUnboundedMixedType($propertyDoc['type']))) {
                $actual[$key] = true;
            }
        }
    }

    foreach (array_keys($actual) as $key) {
        if (! isset($catalog[$key])) {
            $violations[] = 'POLICY_MIXED '.$key.': missing exact reason and regression test';
        }
    }
    foreach (array_keys($catalog) as $key) {
        if (! isset($actual[$key])) {
            $violations[] = 'POLICY_MIXED '.$key.': stale exception';
        }
    }
    sort($violations);

    if ($violations !== []) {
        throw new RuntimeException(implode(PHP_EOL, $violations));
    }
}

function qualityHasUnboundedMixedType(string $type): bool
{
    return preg_match('/(^|[^A-Za-z0-9_])mixed($|[^A-Za-z0-9_])/i', $type) === 1;
}

/**
 * Parse declarations without loading product code, so even an invalid readonly
 * hierarchy can be diagnosed instead of terminating the policy process.
 */
function qualityHygienePolicy(string $root): void
{
    $policyFile = $root.'/tests/Arch/quality-policy.json';
    $policy = json_decode(file_get_contents($policyFile), true, 512, JSON_THROW_ON_ERROR);
    $exceptions = $policy['nonfinal'] ?? null;

    if (! is_array($exceptions)) {
        throw new RuntimeException('POLICY_FINAL '.$policyFile.': missing exact exception catalog');
    }
    foreach ($exceptions as $name => $entry) {
        if (! is_string($name) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+$/', $name)
            || ! is_array($entry) || array_keys($entry) !== ['reason', 'test']
            || ! is_string($entry['reason']) || trim($entry['reason']) === ''
            || ! is_string($entry['test']) || ! preg_match('#^(?:tests|packages/[^/]+/tests)/.+\.php$#', $entry['test'])
            || ! is_file($root.'/'.$entry['test'])) {
            throw new RuntimeException('POLICY_FINAL '.$policyFile.': malformed, broad, or undocumented class '.$name);
        }
    }
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $classes = [];
    $traits = [];
    $actual = [];
    $violations = [];

    foreach (qualitySourceRoots($root) as $sourceRoot) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            $source = file_get_contents($path);
            foreach (token_get_all($source) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
                    && preg_match('/\b(?:Slice[\s_-]*\d+[a-z]*(?:-[a-z]+)?|Part[\s_-]*\d+)\b|(?<![\w.])(?:P\d{2}\.\d+|D\d+)\b|TODO\s*\(slice|(?-i:\bPLAN[23]\.[A-Z]\w*)|§Ex-?\d|research\/P\d|\breview\s+(?:finding\b|(?-i:FIX\b))|(?-i:\bFIX\s+\d)|DEFER\s+#\d|\b[DF]-P\d+-\d+\b|\baudit\s+F\d+\b/i', $token[1])) {
                    $violations[] = 'POLICY_COMMENT '.$path.':'.$token[2].': unexplained history marker';
                }
            }
            $nodes = $parser->parse($source) ?? [];
            $first = $nodes[0] ?? null;
            $strict = $first instanceof Node\Stmt\Declare_
                && count($first->declares) === 1 && $first->stmts === null
                && $first->declares[0]->key->toString() === 'strict_types'
                && $first->declares[0]->value instanceof Node\Scalar\Int_
                && $first->declares[0]->value->value === 1;

            foreach ($finder->findInstanceOf($nodes, Node\Stmt\Declare_::class) as $declare) {
                foreach ($declare->declares as $directive) {
                    if ($directive->key->toString() === 'strict_types'
                        && (! $directive->value instanceof Node\Scalar\Int_ || $directive->value->value !== 1)) {
                        $strict = false;
                    }
                }
            }

            if (! $strict) {
                $violations[] = 'POLICY_STRICT '.$path.': first statement must declare(strict_types=1)';
            }
            $nodes = (new NodeTraverser(new NameResolver))->traverse($nodes);
            foreach ($finder->findInstanceOf($nodes, Node\Stmt\Trait_::class) as $trait) {
                $traits[$trait->namespacedName->toString()] = $trait;
            }
            foreach ($finder->findInstanceOf($nodes, Node\Stmt\Class_::class) as $class) {
                $name = $class->name === null ? $path.':'.$class->getStartLine() : $class->namespacedName->toString();
                $classes[$name] = ['node' => $class, 'path' => $path];

                if ($class->name !== null && ! $class->isAbstract() && ! $class->isFinal()) {
                    $actual[$name] = true;

                    if (! isset($exceptions[$name])) {
                        $violations[] = 'POLICY_FINAL '.$path.':'.$class->getStartLine().': '.$name.' requires final or an exact extension exception';
                    }
                }
            }
        }
    }
    foreach (array_keys($exceptions) as $name) {
        if (! isset($actual[$name])) {
            $violations[] = 'POLICY_FINAL '.$name.': stale exception';
        }
    }
    foreach ($classes as $name => ['node' => $class, 'path' => $path]) {
        if ($class->extends !== null) {
            $parent = $class->extends->toString();
            $parentReadonly = isset($classes[$parent]) ? $classes[$parent]['node']->isReadonly()
                : (class_exists($parent) ? (new ReflectionClass($parent))->isReadOnly() : null);

            if ($parentReadonly !== null && $parentReadonly !== $class->isReadonly()) {
                $violations[] = 'POLICY_READONLY '.$path.': '.$name.' must match parent '.$parent;
            }
        }

        if (! $class->isReadonly()) {
            continue;
        }
        $definitions = [$class];
        $visited = [];
        for ($index = 0; $index < count($definitions); $index++) {
            $definition = $definitions[$index];
            foreach ($definition->getTraitUses() as $use) {
                foreach ($use->traits as $traitName) {
                    $trait = $traitName->toString();

                    if (isset($traits[$trait]) && ! isset($visited[$trait])) {
                        $visited[$trait] = true;
                        $definitions[] = $traits[$trait];
                    }
                }
            }
            foreach ($definition->getProperties() as $property) {
                if ($property->isStatic() || $property->type === null
                    || array_any($property->props, static fn (Node\PropertyItem $item): bool => $item->default !== null)) {
                    $violations[] = 'POLICY_READONLY '.$path.':'.$property->getStartLine().': invalid readonly property';
                }
            }
            $constructor = $definition->getMethod('__construct');
            foreach ($constructor?->params ?? [] as $parameter) {
                if ($parameter->flags !== 0 && $parameter->type === null) {
                    $violations[] = 'POLICY_READONLY '.$path.':'.$parameter->getStartLine().': invalid readonly promotion';
                }
            }
        }
    }
    sort($violations);

    if ($violations !== []) {
        throw new RuntimeException(implode(PHP_EOL, $violations));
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

    if ($mode === 'public-types' || $mode === 'all') {
        qualityPublicTypesPolicy($root);
    }

    if ($mode === 'hygiene' || $mode === 'all') {
        qualityHygienePolicy($root);
    }
    fwrite(STDOUT, 'OK quality policy mode='.$mode.(isset($options['final']) ? ' final' : '').PHP_EOL);
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
