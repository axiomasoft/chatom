<?php

declare(strict_types=1);

/**
 * P03 glossary renamer. Text-level, case-form aware, driven by a rules CSV
 * (default: artifacts/P03/rename-rules.csv, built by `rules`). Run from the repository root.
 *
 *   php <this> rules                                 # build artifacts/P03/rename-rules.csv (baseline + P00.5 map)
 *   php <this> scan    --channel=php|js|docs [--ids=a,b]   # TSV: id, form, file, count (read-only)
 *   php <this> collide --channel=… [--ids=…]         # identifiers the rename would produce that already exist
 *   php <this> apply   --channel=… --ids=…           # rewrite file contents (exceptions first, then rules)
 *   php <this> paths   --channel=… --ids=…           # git mv files whose path contains a form
 *   php <this> verify  --channel=… --ids=…           # exit 1 if any `from` form remains
 *   php <this> patterns [--ids=…]                    # JSON: compiled regexes per rule (glossary gate data)
 *
 * Why text-level instead of Rector/ts-morph: Rector 2.x has no parameter/named-argument
 * rename and RenameMethodRector is per class (research/P03-design-rag.md E1); ts-morph
 * does not see .vue files nor wire strings (E2). A glossary term is removed from every
 * surface at once, so one consistent textual rewrite + tests is complete by construction.
 *
 * Rule matches: term (every case form, substring), exact (literal, not adjacent to
 * [A-Za-z0-9_-]), literal (literal, anywhere), regex (PCRE body, `to` may use $1). Forms of a term (Studly input words):
 * Studly, camel, snake, kebab, UPPER_SNAKE, "lower words", "Capitalized words".
 */

$root = getcwd();
$plan = $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API';
$rulesFile = getenv('P03_RULES') ?: $plan.'/artifacts/P03/rename-rules.csv';
$exceptionsFile = getenv('P03_EXCEPTIONS') ?: $plan.'/artifacts/P03-design/term-exceptions-p03.tsv';

$cmd = $argv[1] ?? '';
$opt = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $a, $m)) {
        $opt[$m[1]] = $m[2];
    }
}

// ---------------------------------------------------------------------------------------
/** @return list<string> words of a Studly/camel/snake/kebab/space name */
function words(string $name): array
{
    $name = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $name);

    return array_values(array_filter(preg_split('/[\s_\-]+/', strtolower((string) $name)) ?: []));
}

/** @return array<string, string> form(from) => form(to), longest first */
function forms(string $from, string $to): array
{
    [$f, $t] = [words($from), words($to)];
    $make = static fn (array $w): array => [
        'studly' => implode('', array_map('ucfirst', $w)),
        'camel' => lcfirst(implode('', array_map('ucfirst', $w))),
        'snake' => implode('_', $w),
        'kebab' => implode('-', $w),
        'upper' => strtoupper(implode('_', $w)),
        'words' => implode(' ', $w),
        'cwords' => ucfirst(implode(' ', $w)),
    ];
    [$ff, $tf] = [$make($f), $make($t)];
    $pairs = [];
    foreach ($ff as $k => $v) {
        $pairs[$v] = $tf[$k];
    }
    uksort($pairs, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));

    return $pairs;
}

/** @return list<array{id:string, match:string, from:string, to:string, channels:list<string>, scope:string}> */
function loadRules(string $file, ?string $ids): array
{
    if (! is_file($file)) {
        fwrite(STDERR, "rules file missing: {$file} (run `rules` first)\n");
        exit(2);
    }
    $want = $ids === null ? null : array_flip(explode(',', $ids));
    $rules = [];
    foreach (array_slice(file($file, FILE_IGNORE_NEW_LINES), 1) as $line) {
        if (trim($line) === '') {
            continue;
        }
        $c = str_getcsv($line, ',', '"', '');
        $r = ['id' => $c[0], 'match' => $c[1], 'from' => $c[2], 'to' => $c[3], 'channels' => explode('|', $c[4]), 'scope' => $c[5] ?? ''];
        if ($want === null || isset($want[$r['id']])) {
            $rules[] = $r;
        }
    }
    if ($want !== null && count($rules) !== count($want)) {
        fwrite(STDERR, "unknown rule id in --ids\n");
        exit(2);
    }

    return $rules;
}

/** @return array<string, string> pattern => replacement for one rule */
function patterns(array $r): array
{
    $out = [];
    if ($r['match'] === 'regex') {
        return ['/'.str_replace('/', '\\/', $r['from']).'/' => $r['to']];
    }
    $pairs = $r['match'] === 'term' ? forms($r['from'], $r['to']) : [$r['from'] => $r['to']];
    foreach ($pairs as $from => $to) {
        if ($from === '' || $from === $to) {
            continue;
        }
        $q = preg_quote($from, '/');
        $out[$r['match'] === 'exact' ? '/(?<![A-Za-z0-9_\\-])'.$q.'(?![A-Za-z0-9_]|-(?!>))/' : '/'.$q.'/'] = $to;
    }

    return $out;
}

function inScope(string $file, string $scope): bool
{
    if ($scope === '') {
        return true;
    }
    foreach (explode(';', $scope) as $glob) {
        if (fnmatch($glob, $file, FNM_PATHNAME) || fnmatch($glob, $file)) {
            return true;
        }
    }

    return false;
}

/** Channel file sets — research/P03-design.md §3.4. */
function channelFiles(string $root, string $channel): array
{
    exec('cd '.escapeshellarg($root).' && git ls-files', $all);
    // tests/Golden/** changes only through tests/Golden/rename-map.json (golden-map.php + golden.php apply-map).
    $excluded = '#^(plans|audits|planning|\.claude|art|storage|tests/Golden|tests/Arch/fixtures/glossary)/|^tests/Arch/glossary-forbidden\.json$|(^|/)(CHANGELOG\.md|composer\.lock|pnpm-lock\.yaml|package-lock\.json)$|\.(png|jpg|jpeg|gif|svg|ico|woff2?|ttf|webp|mp3|ogg|wav|zip|gz|phar)$#';
    $js = '#\.(ts|tsx|vue|css|mjs|cjs|js)$|(^|/)package\.json$|(^|/)tsconfig[^/]*\.json$|^tests/Arch/__snapshots__/client-surface\.snapshot\.txt$|^(packages/[^/]+/js|apps)/#';
    $docs = '#\.md$#';
    $out = [];
    foreach ($all as $f) {
        if (preg_match($excluded, $f) || ! is_file($root.'/'.$f)) {
            continue;
        }
        $isJs = (bool) preg_match($js, $f);
        $isDocs = ! $isJs && (bool) preg_match($docs, $f);
        $ok = match ($channel) {
            'js' => $isJs,
            'docs' => $isDocs,
            'php' => ! $isJs && ! $isDocs,
            default => (fwrite(STDERR, "unknown channel {$channel}\n") && exit(2)),
        };
        if ($ok) {
            $out[] = $f;
        }
    }

    return $out;
}

/** @return list<array{rule:string, path:string, contains:string, from:string, to:string}> */
function loadExceptions(string $file): array
{
    if (! is_file($file)) {
        return [];
    }
    $out = [];
    foreach (array_slice(file($file, FILE_IGNORE_NEW_LINES), 1) as $line) {
        if (trim($line) === '' || str_starts_with($line, '#')) {
            continue;
        }
        [$rule, $path, $contains, $from, $to] = explode("\t", $line);
        $out[] = compact('rule', 'path', 'contains', 'from', 'to');
    }

    return $out;
}

/** Preserve explicitly documented non-domain G-rule occurrences. */
function preserveExceptions(string $file, string $code, array $rules, array $exceptions): array
{
    $lines = explode("\n", $code);
    $restore = [];
    $active = array_flip(array_column($rules, 'id'));
    foreach ($exceptions as $e) {
        if ($e['path'] !== $file || ! isset($active[$e['rule']]) || $e['from'] !== $e['to']) {
            continue;
        }
        $currentNeedle = $e['contains'];
        foreach ($rules as $r) {
            if ($r['id'] !== $e['rule'] && inScope($file, $r['scope'])) {
                foreach (patterns($r) as $re => $to) {
                    $currentNeedle = (string) preg_replace($re, $r['match'] === 'regex' ? $to : addcslashes($to, '\\$'), $currentNeedle);
                }
            }
        }
        foreach ($lines as $i => $line) {
            if (! str_contains($line, $e['contains']) && ! str_contains($line, $currentNeedle)) {
                continue;
            }
            $token = '__PRESERVEDTERM'.count($restore).'__';
            $pattern = '/(?<![A-Za-z0-9_\\-])'.preg_quote($e['from'], '/').'(?![A-Za-z0-9_]|-(?!>))/';
            $lines[$i] = (string) preg_replace($pattern, $token, $line);
            $restore[$token] = $e['from'];
        }
    }

    return [implode("\n", $lines), $restore];
}

function rewrite(string $file, string $code, array $rules, array $exceptions): string
{
    [$code, $restore] = preserveExceptions($file, $code, $rules, $exceptions);
    $active = array_flip(array_column($rules, 'id'));
    $lines = explode("\n", $code);
    foreach ($exceptions as $e) {
        if ($e['path'] !== $file || ! isset($active[$e['rule']])) {
            continue;
        }
        foreach ($lines as $i => $l) {
            if (str_contains($l, $e['contains'])) {
                foreach (forms($e['from'], $e['to']) as $a => $b) {
                    $lines[$i] = str_replace($a, $b, $lines[$i]);
                }
            }
        }
    }
    $code = implode("\n", $lines);
    foreach ($rules as $r) {
        if (inScope($file, $r['scope'])) {
            foreach (patterns($r) as $re => $to) {
                $code = (string) preg_replace($re, $r['match'] === 'regex' ? $to : addcslashes($to, '\\$'), $code);
            }
        }
    }

    return strtr($code, $restore);
}

// ---------------------------------------------------------------------------------------
switch ($cmd) {
    case 'rules':
        // Baseline (D23/D31, normative from P03 design) + P00.5 rows not already covered.
        $base = array_slice(file($plan.'/artifacts/P03-design/rename-rules-p03.csv', FILE_IGNORE_NEW_LINES), 1);
        $out = ["id,match,from,to,channels,scope,source,note"];
        $seen = [];
        $baseFrom = [];
        foreach ($base as $line) {
            $c = str_getcsv($line, ',', '"', '');
            $seen[strtolower($c[2]).'>'.strtolower($c[3])] = true;
            $baseFrom[strtolower($c[2])] = $c[3];
            $out[] = $line;
        }
        $conflicts = 0;
        $map = $plan.'/artifacts/P00/rename-map-glossary.csv';
        $added = 0;
        if (is_file($map)) {
            $surfaceChannel = ['ts-type' => 'js', 'ts-field' => 'js', 'npm' => 'js'];
            $byPair = [];
            foreach (array_slice(file($map, FILE_IGNORE_NEW_LINES), 1) as $line) {
                [$surface, $old, $new, , $source, $rule] = array_pad(str_getcsv($line, ',', '"', ''), 6, '');
                $key = strtolower($old).'>'.strtolower($new);
                if (isset($seen[$key])) {
                    continue;
                }
                if (isset($baseFrom[strtolower($old)])) {
                    // Glossary v1 must not contradict an accepted D23/D31 baseline row.
                    fwrite(STDERR, "CONFLICT {$surface} {$old} -> {$new} vs baseline -> {$baseFrom[strtolower($old)]}\n");
                    $conflicts++;
                    continue;
                }
                $ch = $surfaceChannel[$surface] ?? 'php';
                $byPair[$key] ??= ['old' => $old, 'new' => $new, 'channels' => [], 'source' => $source, 'rule' => $rule];
                $byPair[$key]['channels'][$ch] = true;
            }
            ksort($byPair);
            foreach ($byPair as $key => $p) {
                $channels = array_keys($p['channels'] + ['docs' => true]);
                sort($channels);
                $match = in_array($p['rule'], ['term', 'exact', 'literal'], true) ? $p['rule'] : 'exact';
                if ($p['old'] === 'DefaultChatPanel') {
                    $p['old'] = 'DefaultChatSpace';
                }
                if ($p['old'] === 'extensions') {
                    $channels = ['docs', 'js', 'php'];
                }
                $id = 'G'.str_pad((string) ++$added, 2, '0', STR_PAD_LEFT);
                $out[] = implode(',', [$id, $match, $p['old'], $p['new'], implode('|', $channels), '', $p['source'] ?: 'glossary v1', 'from P00.5 rename-map']);
            }
        }
        $extra = $plan.'/artifacts/P03/glossary-synonym-rules.csv';
        if (is_file($extra)) {
            foreach (array_slice(file($extra, FILE_IGNORE_NEW_LINES), 1) as $line) {
                $out[] = $line;
            }
        }
        if ($conflicts > 0) {
            exit(1);
        }
        @mkdir(dirname($rulesFile), 0777, true);
        file_put_contents($rulesFile, implode("\n", $out)."\n");
        fwrite(STDOUT, sprintf("wrote %s: %d baseline + %d glossary rows\n", $rulesFile, count($base), $added));
        break;

    case 'scan':
    case 'verify':
        $rules = loadRules($rulesFile, $opt['ids'] ?? null);
        $channel = $opt['channel'] ?? '';
        $exceptions = array_merge(loadExceptions($exceptionsFile), loadExceptions($plan.'/artifacts/P03/term-exceptions-extra.tsv'));
        $bad = 0;
        foreach (channelFiles($root, $channel) as $file) {
            $code = (string) file_get_contents($root.'/'.$file);
            [$code] = preserveExceptions($file, $code, $rules, $exceptions);
            foreach ($rules as $r) {
                if (! in_array($channel, $r['channels'], true) || ! inScope($file, $r['scope'])) {
                    continue;
                }
                foreach (patterns($r) as $re => $to) {
                    $n = preg_match_all($re, $code);
                    $pathHit = preg_match($re, $file) === 1;
                    if ($n > 0 || $pathHit) {
                        fwrite(STDOUT, implode("\t", [$r['id'], trim($re, '/'), $file, $n, $pathHit ? 'path' : '-'])."\n");
                        $bad++;
                    }
                }
            }
        }
        if ($cmd === 'verify') {
            exit($bad === 0 ? 0 : 1);
        }
        break;

    case 'preservations':
        $rules = loadRules($rulesFile, null);
        $entries = loadExceptions($plan.'/artifacts/P03/term-exceptions-extra.tsv');
        $out = [];
        foreach ($entries as $entry) {
            if ($entry['from'] !== $entry['to']) {
                continue;
            }
            $needle = $entry['contains'];
            foreach ($rules as $rule) {
                if ($rule['id'] === $entry['rule'] || ! inScope($entry['path'], $rule['scope'])) {
                    continue;
                }
                foreach (patterns($rule) as $regex => $to) {
                    $needle = (string) preg_replace($regex, $rule['match'] === 'regex' ? $to : addcslashes($to, '\\$'), $needle);
                }
            }
            $out[] = ['rule' => $entry['rule'], 'path' => $entry['path'], 'contains' => $needle, 'term' => $entry['from']];
        }
        usort($out, static fn (array $a, array $b): int => [$a['path'], $a['rule'], $a['contains']] <=> [$b['path'], $b['rule'], $b['contains']]);
        echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
        break;

    case 'patterns':
        // Compiled PCRE per rule (with delimiters) — the glossary gate data source.
        $out = [];
        foreach (loadRules($rulesFile, $opt['ids'] ?? null) as $r) {
            $out[] = ['id' => $r['id'], 'to' => $r['to'], 'channels' => $r['channels'], 'scope' => $r['scope'], 'regex' => array_keys(patterns($r))];
        }
        fwrite(STDOUT, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        break;

    case 'collide':
        $rules = loadRules($rulesFile, $opt['ids'] ?? null);
        $channel = $opt['channel'] ?? '';
        $existing = [];
        $produced = [];
        foreach (channelFiles($root, $channel) as $file) {
            preg_match_all('/[A-Za-z_][A-Za-z0-9_]*/', (string) file_get_contents($root.'/'.$file), $m);
            foreach (array_unique($m[0]) as $ident) {
                $existing[$ident][] = $file;
                $new = rewrite($file, $ident, array_values(array_filter($rules, static fn (array $r): bool => in_array($channel, $r['channels'], true))), []);
                if ($new !== $ident) {
                    $produced[$new][$ident] = true;
                }
            }
        }
        ksort($produced);
        foreach ($produced as $new => $olds) {
            if (isset($existing[$new])) {
                fwrite(STDOUT, $new."\t<- ".implode(',', array_keys($olds))."\t".implode(',', array_slice(array_unique($existing[$new]), 0, 3))."\n");
            } elseif (count($olds) > 1) {
                fwrite(STDOUT, $new."\t<- ".implode(',', array_keys($olds))."\t(merge)\n");
            }
        }
        break;

    case 'apply':
        $rules = array_values(array_filter(loadRules($rulesFile, $opt['ids'] ?? null), static fn (array $r): bool => in_array($opt['channel'] ?? '', $r['channels'], true)));
        // Design exceptions + executor additions for glossary G-rules only (D-P03-20).
        $exceptions = array_merge(loadExceptions($exceptionsFile), loadExceptions($plan.'/artifacts/P03/term-exceptions-extra.tsv'));
        $changed = 0;
        foreach (channelFiles($root, $opt['channel'] ?? '') as $file) {
            $code = (string) file_get_contents($root.'/'.$file);
            $new = rewrite($file, $code, $rules, $exceptions);
            if ($new !== $code) {
                file_put_contents($root.'/'.$file, $new);
                $changed++;
            }
        }
        fwrite(STDOUT, "apply: {$changed} files changed\n");
        break;

    case 'paths':
        $rules = array_values(array_filter(loadRules($rulesFile, $opt['ids'] ?? null), static fn (array $r): bool => in_array($opt['channel'] ?? '', $r['channels'], true)));
        $moves = 0;
        foreach (channelFiles($root, $opt['channel'] ?? '') as $file) {
            $target = rewrite($file, $file, $rules, []);
            if ($target === $file) {
                continue;
            }
            if (file_exists($root.'/'.$target)) {
                fwrite(STDERR, "target exists: {$file} -> {$target}\n");
                exit(1);
            }
            @mkdir(dirname($root.'/'.$target), 0777, true);
            exec('cd '.escapeshellarg($root).' && git mv '.escapeshellarg($file).' '.escapeshellarg($target).' 2>&1', $o, $code);
            if ($code !== 0) {
                fwrite(STDERR, implode("\n", $o)."\n");
                exit(1);
            }
            fwrite(STDOUT, "mv {$file} -> {$target}\n");
            $moves++;
        }
        exec('cd '.escapeshellarg($root)." && find packages tests docs examples scripts -depth -type d -empty -not -path '*/vendor/*' -not -path '*/node_modules/*' -delete 2>/dev/null");
        fwrite(STDOUT, "paths: {$moves} files moved\n");
        break;

    default:
        fwrite(STDERR, "usage: rename-terms.php rules|scan|collide|apply|paths|verify|patterns [--channel=php|js|docs] [--ids=a,b]\n");
        exit(2);
}
