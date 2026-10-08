<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Services;

use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Composer\InstalledVersions;

/** Read-only snapshot of what chatom runs with: packages, plugins, spaces, capabilities and the definitions cache. */
final readonly class AboutReport
{
    public function __construct(private RuntimeDefinitions $definitions, private DefinitionsLoader $loader) {}

    /** @return array{version: string, packages: array<string, string>, plugins: list<string>, disabled: list<string>, spaces: list<string>, capabilities: list<string>, cache: array{path: string, cached: bool}, digest: string} */
    public function toArray(): array
    {
        $packages = [];

        foreach (InstalledVersions::getInstalledPackages() as $name) {
            if ($name === 'axiomasoft/chatom' || str_starts_with($name, 'axiomasoft/chatom-')) {
                $packages[$name] = InstalledVersions::getPrettyVersion($name) ?? 'unknown';
            }
        }
        ksort($packages);

        $spaces = array_keys($this->definitions->spaces->all());
        sort($spaces);
        $capabilities = $this->definitions->plugins->capabilityIds();
        sort($capabilities);
        $cachePath = $this->loader->cache()->path();

        return [
            'version' => $packages['axiomasoft/chatom'] ?? 'unknown',
            'packages' => $packages,
            'plugins' => $this->definitions->plugins->order,
            'disabled' => $this->definitions->plugins->disabled,
            'spaces' => $spaces,
            'capabilities' => $capabilities,
            'cache' => ['path' => $cachePath, 'cached' => is_file($cachePath)],
            'digest' => $this->definitions->digest,
        ];
    }

    /** @return array<string, string> the `php artisan about` section */
    public function summary(): array
    {
        $report = $this->toArray();

        return [
            'Version' => $report['version'],
            'Packages' => (string) count($report['packages']),
            'Plugins' => count($report['plugins']).' enabled, '.count($report['disabled']).' disabled',
            'Spaces' => (string) count($report['spaces']),
            'Definitions cache' => $report['cache']['cached'] ? 'cached' : 'not cached',
        ];
    }
}
