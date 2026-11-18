<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\SectionCompiler;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Illuminate\Foundation\Auth\User;
use Packman\Config\Data\CompileContext;

require __DIR__.'/../vendor/autoload.php';

$check = in_array('--check', $argv, true);
$root = dirname(__DIR__);
$sections = [];
$roots = [];
$ownerOfRoot = [];
$packageRoots = [];

$catalogue = OwnersCatalogue::fromRoot($root);

// A provider's config sections belong to the unit its class file lives in (the catalogue paths), not to a manifest.
foreach ($catalogue->providers() as $provider) {
    $package = $catalogue->unitOfPath((string) (new ReflectionClass($provider))->getFileName())
        ?? throw new RuntimeException("Provider [{$provider}] lives outside the ownership catalogue.");

    foreach (defined($provider.'::CONFIG_SECTIONS') ? constant($provider.'::CONFIG_SECTIONS') : [] as $class) {
        $sections[] = new $class;
        $packageRoots[$package] = explode('.', (new $class)->key())[0];
    }
}

foreach ($catalogue->directories('config') as $package => $directory) {
    foreach (glob($directory.'/*.php') ?: [] as $file) {
        $configRoot = basename($file, '.php');
        $roots[$configRoot] = require $file;
        $ownerOfRoot[$configRoot] = $package;
    }
}

$context = new CompileContext('testing', 'sqlite', ['sqlite'], User::class, false, extras: ['stages' => ['attachments']]);
$schema = (new SectionCompiler)->compile($sections, $roots, $context)->schema;
$packages = [];

foreach ($schema as $row) {
    $configRoot = explode('.', $row['path'])[0];
    $packages[$ownerOfRoot[$configRoot]][] = $row;
}

ksort($packages);
$outputs = [];
$markdown = '';
$cell = static fn (mixed $value): string => str_replace(['|', "\r", "\n"], ['&#124;', '', '<br>'], (string) $value);

foreach ($packages as $package => $keys) {
    $outputs[($catalogue->directories('resources')[$package] ?? throw new RuntimeException("Unit [{$package}] declares no resources path.")).'/contracts/config-schema.json'] = json_encode([
        '$schema' => 'urn:chatom:config-schema:v1',
        'package' => $package,
        'root' => $packageRoots[$package],
        'keys' => $keys,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    $markdown .= '## '.ucfirst($package).' — `config/'.$packageRoots[$package].".php`\n\n";
    $markdown .= "| Key | Type | Default | Range / values | Purpose |\n| --- | --- | --- | --- | --- |\n";

    foreach ($keys as $key) {
        $range = isset($key['min'], $key['max']) ? $key['min'].'..'.$key['max'] : '';

        if (isset($key['allowed'])) {
            $range = implode(', ', $key['allowed']);
        }

        if ($key['unsafe'] ?? false) {
            $range .= ($range === '' ? '' : '; ').'unsafe';
        }

        $default = json_encode($key['default'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $markdown .= '| `'.$cell($key['path']).'` | `'.$cell($key['type']).'` | `'.$cell($default).'` | '.$cell($range).' | '.$cell($key['doc'])." |\n";
    }

    $markdown .= "\n";
}

$docPath = $root.'/docs/reference/config-schema.md';
$doc = (string) file_get_contents($docPath);
$begin = '<!-- config-schema:begin -->';
$end = '<!-- config-schema:end -->';
$beginPos = strpos($doc, $begin);
$endPos = strpos($doc, $end);

if ($beginPos === false || $endPos === false || $endPos < $beginPos) {
    fwrite(STDERR, "config-schema: missing or invalid generated block markers\n");
    exit(1);
}

$outputs[$docPath] = substr($doc, 0, $beginPos).$begin."\n\n".rtrim($markdown)."\n\n".$end.substr($doc, $endPos + strlen($end));
$stale = false;

foreach ($outputs as $path => $content) {
    if (is_file($path) && file_get_contents($path) === $content) {
        continue;
    }

    if ($check) {
        fwrite(STDERR, 'config-schema: stale '.substr($path, strlen($root) + 1)."\n");
        $stale = true;

        continue;
    }

    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents($path, $content);
}

if ($stale) {
    exit(1);
}

echo 'config-schema: '.count($packages).' packages OK ('.implode(', ', array_keys($packages)).")\n";
