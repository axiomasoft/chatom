<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Illuminate\Console\Command;

/** @phpstan-import-type NormalizedDeclarations from PluginRegistrar */
final readonly class HttpCompiler
{
    public function __construct(private ContributionChecks $checks) {}

    /**
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: NormalizedDeclarations}>  $enabled
     * @return array{routes: list<string>, commands: list<class-string>}
     */
    public function compile(array $enabled): array
    {
        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['commands'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'commands', $class, Command::class);
            }

            foreach ($declarations['routes'] ?? [] as $file) {
                if (preg_match('#^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', $file) !== 1 || ! is_file($file)) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} routes ".$file.' is not an absolute path to a file';
                }
            }
        }

        $routes = [];
        $commands = [];

        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['commands'] ?? [] as $value) {
                if (! $this->checks->claim('command', $value, $id)) {
                    continue;
                }

                if (class_exists($value)) {
                    $commands[] = $value;
                }
            }

            foreach ($declarations['routes'] ?? [] as $route) {
                if ($this->checks->claim('route file', $route, $id, $node['class'].'::routes '.$route)) {
                    $routes[] = $route;
                }
            }
        }

        return [
            'routes' => $routes,
            'commands' => $commands,
        ];
    }
}
