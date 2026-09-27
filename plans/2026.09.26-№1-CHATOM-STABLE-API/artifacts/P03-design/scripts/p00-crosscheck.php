<?php

declare(strict_types=1);

/**
 * P00.5 ↔ P03 cross-check (read-only; run by P00.5 from the repository root).
 *
 *   php <this>     # exit 0 when artifacts/P00/move-map-packages.csv agrees with the P03 module map
 *
 * For every P00.5 row whose type is in the P03 map (old_fqcn translated through
 * artifacts/P02-design/move-map-p02.csv): new_fqcn must equal the P03 new_fqcn exactly and,
 * for core rows, module must be its first segment after Chatom\ ('' for root types).
 * The rename rules check is separate: `php …/rename-terms.php rules` must exit 0.
 */

$pl = getcwd().'/plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts';
$csv = static fn (string $file): array => array_map(
    static fn (string $l): array => str_getcsv($l, ',', '"', ''),
    array_slice(file($file, FILE_IGNORE_NEW_LINES), 1),
);

$p02 = [];
foreach ($csv($pl.'/P02-design/move-map-p02.csv') as $c) {
    if ($c[1] !== 'new') {
        $p02[$c[2]] = $c[3];
    }
}
$map = [];
foreach ($csv($pl.'/P03-design/module-map-p03.csv') as $c) {
    $map[$c[2]] = $c[3];
}

$bad = 0;
$checked = 0;
foreach ($csv($pl.'/P00/move-map-packages.csv') as $c) {
    [$oldFqcn, $newPackage, $newFqcn, $module] = [$c[1], $c[3], $c[4], $c[5]];
    $post = array_key_exists($oldFqcn, $p02) ? $p02[$oldFqcn] : $oldFqcn;
    if ($post === '' || ! isset($map[$post])) {
        continue;
    }
    $checked++;
    $want = $map[$post];
    if ($newFqcn !== $want) {
        fwrite(STDOUT, "NEW_FQCN {$oldFqcn}: {$newFqcn} != {$want}\n");
        $bad++;
    }
    $segments = explode('\\', substr($want, strlen('Chatom\\')));
    $wantModule = $newPackage === 'core' && count($segments) > 1 ? $segments[0] : '';
    if ($newPackage === 'core' && $module !== $wantModule) {
        fwrite(STDOUT, "MODULE {$oldFqcn}: {$module} != {$wantModule}\n");
        $bad++;
    }
}
fwrite(STDOUT, "checked={$checked} bad={$bad}\n");
exit($bad === 0 ? 0 : 1);
