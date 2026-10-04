<?php

declare(strict_types=1);

/**
 * Builds phpstan-baseline-renames.json for scripts/phpstan-baseline-guard.php --renames.
 * P03 moves files and renames symbols, so every PHPStan baseline key of the phase base
 * (path + identifier + message) changes spelling without the error set growing. The guard
 * translates base keys through this map before comparing. Run from the repository root:
 *
 *   php <this> --base=$(cat plans/…/artifacts/P03/base-ref.txt) --items=P03.1[,P03.2] [--ids=S01,…]
 *
 * Translation = module-map FQCN pairs (both escape forms) + source-path pairs of the listed
 * items, then rename rules (php channel, unscoped) of --ids. Output: {"<old key>": "<new key>"}
 * sorted; keys joined as the guard joins them (path TAB identifier TAB message).
 */

use Nette\Neon\Neon;

$root = getcwd();
require $root.'/vendor/autoload.php';
$plan = $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API';
$src = (string) file_get_contents(__DIR__.'/rename-terms.php');
$start = (int) strpos($src, 'function words(');
eval(substr($src, $start, (int) strpos($src, 'function inScope(') - $start));

$opt = getopt('', ['base:', 'items:', 'ids::']);
$base = (string) ($opt['base'] ?? '');
$items = explode(',', (string) ($opt['items'] ?? ''));
if ($base === '' || $items === ['']) {
    fwrite(STDERR, "usage: baseline-renames.php --base=<ref> --items=P03.1[,…] [--ids=…]\n");
    exit(2);
}

// FQCN + path pairs from the (executed) module map.
$mapFile = getenv('P03_MODULE_MAP') ?: $plan.'/artifacts/P03/module-map.csv';
$pairs = [];
foreach (array_slice(file($mapFile, FILE_IGNORE_NEW_LINES), 1) as $line) {
    [$item, $action, $old, $new, $pkg] = str_getcsv($line, ',', '"', '');
    if (! in_array($item, $items, true) || $action === 'keep') {
        continue;
    }
    $pairs[$old] = $new;
    $pairs[str_replace('\\', '\\\\', $old)] = str_replace('\\', '\\\\', $new);
    $oldPkg = str_starts_with($old, 'Chatom\\Voice\\') ? 'voice' : $pkg;
    $oldRoot = $oldPkg === 'core' ? 'Chatom\\' : ($oldPkg === 'voice' ? 'Chatom\\Voice\\' : 'Chatom\\'.str_replace(' ', '', ucwords(str_replace('-', ' ', $pkg))).'\\');
    $newRoot = $pkg === 'core' ? 'Chatom\\' : 'Chatom\\'.str_replace(' ', '', ucwords(str_replace('-', ' ', $pkg))).'\\';
    if ($action !== 'merge') {
        $pairs['packages/'.$oldPkg.'/src/'.str_replace('\\', '/', substr($old, strlen($oldRoot))).'.php']
            = 'packages/'.$pkg.'/src/'.str_replace('\\', '/', substr($new, strlen($newRoot))).'.php';
    }
}
uksort($pairs, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));

$rules = [];
if (isset($opt['ids'])) {
    $rules = array_values(array_filter(loadRules(getenv('P03_RULES') ?: $plan.'/artifacts/P03/rename-rules.csv', (string) $opt['ids']),
        static fn (array $r): bool => in_array('php', $r['channels'], true) && $r['scope'] === ''));
}
$translate = static function (string $s) use ($pairs, $rules): string {
    $s = strtr($s, $pairs);
    foreach ($rules as $r) {
        foreach (patterns($r) as $re => $to) {
            $s = (string) preg_replace($re, $r['match'] === 'regex' ? $to : addcslashes($to, '\\$'), $s);
        }
    }

    return $s;
};

$neon = (string) shell_exec('git show '.escapeshellarg($base.':phpstan-baseline.neon').' 2>/dev/null');
$entries = trim($neon) === '' ? [] : (Neon::decode($neon)['parameters']['ignoreErrors'] ?? []);
$out = [];
foreach ($entries as $e) {
    $key = ($e['path'] ?? '-')."\t".($e['identifier'] ?? '-')."\t".($e['message'] ?? $e['rawMessage'] ?? '');
    $new = $translate($key);
    if ($new !== $key) {
        $out[$key] = $new;
    }
}
ksort($out);
file_put_contents($root.'/phpstan-baseline-renames.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
fwrite(STDOUT, 'renamed baseline keys: '.count($out)."\n");
