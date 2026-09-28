<?php

declare(strict_types=1);

/**
 * P04 reconciliation between the design proposal (classification-p04.tsv) and the real tree. Run from the repository root.
 *
 *   php <this>           # P04.1: baseline R2 set vs proposal rows (after the first baseline write)
 *   php <this> --final   # P04.5: gate must be clean; writes artifacts/P04/classification-final.tsv; lists deviations
 *
 * A deviation is not an error by itself: every one must be covered by a D-P04-X* line (research/P04-design.md D-P04-24).
 */

$root = getcwd();
$plan = $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API';
// The proposal predates the accepted P03 vocabulary changes. Apply its
// recorded exact PHP type-token renames without rewriting the frozen TSV.
$renames = [];
$rules = fopen($plan.'/artifacts/P03/rename-rules.csv', 'r');
$header = fgetcsv($rules, escape: '');
while (($row = fgetcsv($rules, escape: '')) !== false) {
    $rule = array_combine($header, $row);
    if ($rule['match'] === 'exact' && $rule['scope'] === ''
        && in_array('php', explode('|', $rule['channels']), true)
        && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $rule['from']) === 1) {
        $renames[$rule['from']] = $rule['to'];
    }
}
fclose($rules);
$currentName = static fn (string $fqcn): string => implode('\\', array_map(
    static fn (string $part): string => $renames[$part] ?? $part,
    explode('\\', $fqcn),
));
$proposal = [];
foreach (array_slice(file($plan.'/artifacts/P04-design/classification-p04.tsv', FILE_IGNORE_NEW_LINES), 1) as $line) {
    $c = explode("\t", $line);
    $proposal[$currentName($c[0])] = ['verdict' => $c[4], 'item' => $c[5], 'target' => $currentName($c[8])];
}

if (! in_array('--final', $argv, true)) {
    $baseline = json_decode((string) file_get_contents($root.'/tests/Arch/api-classification-baseline.json'), true, flags: JSON_THROW_ON_ERROR);
    $r2 = [];
    foreach ($baseline['violations'] as $v) {
        if (preg_match('/^R2 (\S+) unclassified$/', $v, $m) === 1) {
            $r2[$m[1]] = true;
        }
    }
    $missing = array_diff(array_keys($proposal), array_keys($r2));
    $extra = array_diff(array_keys($r2), array_keys($proposal));
    foreach ($missing as $f) {
        fwrite(STDOUT, "MISSING_IN_BASELINE {$f} (proposal {$proposal[$f]['verdict']} {$proposal[$f]['item']})\n");
    }
    foreach ($extra as $f) {
        fwrite(STDOUT, "EXTRA_IN_BASELINE {$f} (no proposal row: new type after design)\n");
    }
    fwrite(STDOUT, sprintf("missing_in_baseline=%d extra_in_baseline=%d\n", count($missing), count($extra)));
    exit(0);
}

require $root.'/vendor/autoload.php';
$surface = Chatom\Tests\Arch\Support\ApiSurface::fromRoot($root);
$violations = $surface->violations();
$rows = ["fqcn\tpackage\tlayer\tkind\tsince"];
$final = [];
foreach ($surface->types() as $fqcn => $owner) {
    if (Chatom\Tests\Arch\Support\ApiSurface::isInternal($fqcn)) {
        continue;
    }
    $c = $surface->classify($fqcn);
    $layer = $c['layer'] === 'spi' ? 'spi-'.$c['kind'] : $c['layer'];
    $final[$fqcn] = $layer;
    $rows[] = implode("\t", [$fqcn, $owner['package'], $layer, $c['kind'] ?? '', $c['since'] ?? '']);
}
@mkdir($plan.'/artifacts/P04', 0777, true);
file_put_contents($plan.'/artifacts/P04/classification-final.tsv', implode("\n", $rows)."\n");

$deviations = 0;
foreach ($proposal as $fqcn => $p) {
    $gone = in_array($p['verdict'], ['internalize', 'replace', 'delete'], true);
    $now = $final[$fqcn] ?? null;
    if ($gone && $now !== null) {
        fwrite(STDOUT, "DEVIATION {$fqcn} still public ({$now}); proposal {$p['verdict']}\n");
        $deviations++;
    } elseif (! $gone && $now !== $p['verdict']) {
        fwrite(STDOUT, "DEVIATION {$fqcn} is ".($now ?? 'gone')."; proposal {$p['verdict']}\n");
        $deviations++;
    }
}
$counts = array_count_values($final);
ksort($counts);
fwrite(STDOUT, sprintf("public_types=%d layers=%s deviations=%d unclassified=%d internal_leaks=%d foreign_internal=%d\n",
    count($final), json_encode($counts), $deviations,
    count(preg_grep('/^R2 /', $violations)), count(preg_grep('/^R5 .*\(internal\)$/', $violations)), count(preg_grep('/^R6 /', $violations))));
exit($violations === [] ? 0 : 1);
