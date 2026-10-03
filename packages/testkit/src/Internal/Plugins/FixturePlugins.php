<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Plugins;

use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Plugins;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use ReflectionClass;

/** Test declarations become ordinary, immutable plugin classes, including their namespace and cache key. */
final class FixturePlugins
{
    /**
     * @param  list<array{string, list<mixed>}>  $calls  registrar method and arguments
     * @return class-string<Plugin>
     */
    public static function add(Application $app, string $namespace, array $calls, string $kind = 'fixture'): string
    {
        $encoded = (new DefinitionsCodec)->encode($calls);
        $hash = hash('sha256', serialize([$kind, $namespace, $encoded]));
        $short = 'ChatomFixture'.$hash;
        $class = $namespace.'\\'.$short;

        if (! class_exists($class, false)) {
            $directory = sys_get_temp_dir().'/chatom-fixture-plugins-'.getmypid();

            if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new LogicException('Cannot create fixture plugin directory.');
            }
            $data = var_export($encoded, true);
            $id = var_export('test.'.$kind.'-'.$hash, true);
            $code = strtr(<<<'PLUGIN'
<?php

declare(strict_types=1);

namespace {{namespace}};

final class {{class}} implements \Chatom\Plugins\Contracts\Plugin
{
    public function manifest(): \Chatom\Plugins\PluginManifest
    {
        return new \Chatom\Plugins\PluginManifest({{id}}, 'chatom/test-fixtures');
    }

    public function register(\Chatom\Plugins\PluginRegistrar $registrar): void
    {
        foreach ((new \Chatom\Configuration\Internal\Services\DefinitionsCodec)->decode({{data}}) as [$method, $arguments]) {
            $registrar->$method(...$arguments);
        }
    }
}
PLUGIN, ['{{namespace}}' => $namespace, '{{class}}' => $short, '{{id}}' => $id, '{{data}}' => $data]);
            $path = $directory.'/'.$hash.'.php';

            if (file_put_contents($path, $code, LOCK_EX) === false) {
                throw new LogicException('Cannot write fixture plugin.');
            }
            require $path;
        }

        // Tests may deliberately change declarations after Testbench has booted.
        $binding = $app->getBindings()[RuntimeDefinitions::class];
        $app->offsetUnset(RuntimeDefinitions::class);
        $app->bind(RuntimeDefinitions::class, $binding['concrete'], $binding['shared']);
        Plugins::add($app, $class);

        /** @var class-string<Plugin> $class */
        return $class;
    }

    /** Namespace of a fixture contribution; global fixtures get an alias in a test-only namespace. */
    public static function namespaceOf(string &$class): string
    {
        $namespace = (new ReflectionClass($class))->getNamespaceName();

        if ($namespace !== '') {
            return $namespace;
        }
        $alias = __NAMESPACE__.'\\Fixture'.hash('sha256', $class);

        if (! class_exists($alias, false)) {
            class_alias($class, $alias);
        }
        $class = $alias;

        return __NAMESPACE__;
    }
}
