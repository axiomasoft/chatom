<?php

declare(strict_types=1);

/**
 * P03.6 reconciliation: final FQCN of every module-map row after all P03 renames.
 * Run from the repository root after P03.1–P03.4:
 *
 *   php <this>      # writes artifacts/P03/fqcn-final.tsv; exit 1 if a final file is missing
 *                   # or an old FQCN is still declared somewhere
 *
 * final_fqcn = rename rules (php channel, unscoped) applied to module-map new_fqcn;
 * the file must exist at its PSR-4 path (packages/<pkg>/src/…; package dirs renamed by V05).
 */

$root = getcwd();
$plan = $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API';
$rulesFile = getenv('P03_RULES') ?: $plan.'/artifacts/P03/rename-rules.csv';
$src = (string) file_get_contents(__DIR__.'/rename-terms.php');
$start = (int) strpos($src, 'function words(');
eval(substr($src, $start, (int) strpos($src, 'function inScope(') - $start));

$rules = array_values(array_filter(loadRules($rulesFile, null), static fn (array $r): bool => in_array('php', $r['channels'], true) && $r['scope'] === ''));
$rename = static function (string $s) use ($rules): string {
    foreach ($rules as $r) {
        foreach (patterns($r) as $re => $to) {
            $s = (string) preg_replace($re, $r['match'] === 'regex' ? $to : addcslashes($to, '\\$'), $s);
        }
    }

    return $s;
};

$declared = [];
exec('cd '.escapeshellarg($root)." && git ls-files 'packages/*/src/*.php'", $files);
foreach ($files as $file) {
    $code = (string) file_get_contents($root.'/'.$file);
    $ns = preg_match('/^namespace\s+([^;]+);/m', $code, $m) ? $m[1] : '';
    if (preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $code, $c)) {
        $declared[ltrim($ns.'\\'.$c[1], '\\')] = $file;
    }
}

$out = ["old_fqcn\tfinal_fqcn\tpackage\tfile"];
$bad = 0;
$mapFile = getenv('P03_MODULE_MAP') ?: $plan.'/artifacts/P03/module-map.csv';
foreach (array_slice(file($mapFile, FILE_IGNORE_NEW_LINES), 1) as $line) {
    [, $action, $old, $new, $pkg] = str_getcsv($line, ',', '"', '');
    $final = $rename($new);
    $pkgFinal = $rename($pkg);
    $file = $declared[$final] ?? '';
    if ($file === '') {
        fwrite(STDERR, "MISSING {$final} (row {$old})\n");
        $bad++;
    }
    if ($action !== 'keep' && $old !== $final && isset($declared[$old])) {
        fwrite(STDERR, "STILL DECLARED {$old} in {$declared[$old]}\n");
        $bad++;
    }
    $out[] = implode("\t", [$old, $final, $pkgFinal, $file]);
}
@mkdir($plan.'/artifacts/P03', 0777, true);
file_put_contents($plan.'/artifacts/P03/fqcn-final.tsv', implode("\n", $out)."\n");
fwrite(STDOUT, sprintf("rows=%d missing_or_stale=%d\n", count($out) - 1, $bad));
exit($bad === 0 ? 0 : 1);
