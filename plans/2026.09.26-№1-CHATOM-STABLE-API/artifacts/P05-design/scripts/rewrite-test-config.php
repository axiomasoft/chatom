<?php

declare(strict_types=1);

/**
 * P05.1 mechanical rewrite: test-time writes of chatom config go through ChatomConfig, which also drops the
 * compiled definitions (a bare config([...]) after boot is invisible once config is compiled).
 * Run from the repository root (host PHP >= 8.3, no dependencies):
 *
 *   php <this> [--dry-run] [paths...]        (default paths: tests packages/<pkg>/tests)
 *
 * Rewrites, only when the written key starts with "chatom" (chatom.*, chatom-<pkg>.*):
 *   config([ ... ])                    -> ChatomConfig::override([ ... ])
 *   config()->set('chatom…', v)        -> ChatomConfig::set('chatom…', v)
 *   Config::set('chatom…', v)          -> ChatomConfig::set('chatom…', v)
 *   $app['config']->set('chatom…', v)  -> ChatomConfig::set('chatom…', v)   (not inside defineEnvironment/getEnvironmentSetUp)
 * and adds `use Chatom\Configuration\Testing\ChatomConfig;`. Idempotent. Prints "<file> <n>" per changed file and a total.
 */

$dry = in_array('--dry-run', $argv, true);
$paths = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => ! str_starts_with($a, '--')));
if ($paths === []) {
    $paths = array_merge(['tests'], glob('packages/*/tests', GLOB_ONLYDIR) ?: []);
}

const IMPORT = 'use Chatom\\Configuration\\Testing\\ChatomConfig;';
const PRE_BOOT = ['defineEnvironment', 'getEnvironmentSetUp', 'resolveApplicationConfiguration'];

function rewrite(string $src, int &$count): string
{
    $tokens = token_get_all($src);
    $out = '';
    $n = count($tokens);
    $method = null;
    $depth = 0;
    $methodDepth = null;
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        $text = is_array($t) ? $t[1] : $t;
        if ($text === '{') {
            $depth++;
        } elseif ($text === '}') {
            $depth--;
            if ($methodDepth !== null && $depth < $methodDepth) {
                [$method, $methodDepth] = [null, null];
            }
        }
        if (is_array($t) && $t[0] === T_FUNCTION) {
            $j = next_code($tokens, $i + 1);
            if ($j !== null && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                $method = $tokens[$j][1];
                $methodDepth = $depth + 1;
            }
        }
        $preBoot = in_array($method, PRE_BOOT, true);

        // config([ ... 'chatom…' ... ])
        if (is_array($t) && $t[0] === T_STRING && strtolower($t[1]) === 'config' && ! is_member($tokens, $i)) {
            $p = next_code($tokens, $i + 1);
            $b = $p === null ? null : next_code($tokens, $p + 1);
            if ($p !== null && $tokens[$p] === '(' && $b !== null && $tokens[$b] === '[' && array_writes_chatom($tokens, $b)) {
                $out .= 'ChatomConfig::override';
                $count++;

                continue;
            }
            // config()->set('chatom…'
            if ($p !== null && $tokens[$p] === '(') {
                $close = next_code($tokens, $p + 1);
                $arrow = $close === null ? null : next_code($tokens, $close + 1);
                $set = $arrow === null ? null : next_code($tokens, $arrow + 1);
                if ($close !== null && $tokens[$close] === ')' && is_array($tokens[$arrow] ?? null) && $tokens[$arrow][0] === T_OBJECT_OPERATOR
                    && is_array($tokens[$set] ?? null) && $tokens[$set][1] === 'set' && first_arg_chatom($tokens, $set)) {
                    $out .= 'ChatomConfig::set';
                    $count++;
                    $i = $set;

                    continue;
                }
            }
        }
        // Config::set('chatom…'
        if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && in_array(ltrim($t[1], '\\'), ['Config', 'Illuminate\\Support\\Facades\\Config'], true)) {
            $dc = next_code($tokens, $i + 1);
            $set = $dc === null ? null : next_code($tokens, $dc + 1);
            if ($dc !== null && is_array($tokens[$dc]) && $tokens[$dc][0] === T_DOUBLE_COLON && is_array($tokens[$set] ?? null) && $tokens[$set][1] === 'set' && first_arg_chatom($tokens, $set)) {
                $out .= 'ChatomConfig::set';
                $count++;
                $i = $set;

                continue;
            }
        }
        // $app['config']->set('chatom…' / $this->app['config']->set('chatom…'
        if (! $preBoot && is_array($t) && $t[0] === T_VARIABLE) {
            $end = config_dim_end($tokens, $i);
            if ($end !== null) {
                $arrow = next_code($tokens, $end + 1);
                $set = $arrow === null ? null : next_code($tokens, $arrow + 1);
                if (is_array($tokens[$arrow] ?? null) && $tokens[$arrow][0] === T_OBJECT_OPERATOR && is_array($tokens[$set] ?? null) && $tokens[$set][1] === 'set' && first_arg_chatom($tokens, $set)) {
                    $out .= 'ChatomConfig::set';
                    $count++;
                    $i = $set;

                    continue;
                }
            }
        }
        $out .= $text;
    }

    if ($count > 0 && ! str_contains($out, IMPORT)) {
        $out = add_import($out);
    }

    return $out;
}

function next_code(array $tokens, int $from): ?int
{
    for ($k = $from, $n = count($tokens); $k < $n; $k++) {
        if (! is_array($tokens[$k]) || ! in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            return $k;
        }
    }

    return null;
}

function is_member(array $tokens, int $i): bool
{
    for ($k = $i - 1; $k >= 0; $k--) {
        if (is_array($tokens[$k]) && in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        return is_array($tokens[$k]) && in_array($tokens[$k][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true);
    }

    return false;
}

/** The array literal starting at $open has a top-level string key starting with "chatom". */
function array_writes_chatom(array $tokens, int $open): bool
{
    $level = 0;
    for ($k = $open, $n = count($tokens); $k < $n; $k++) {
        $x = $tokens[$k];
        if ($x === '[' || $x === '(') {
            $level++;
        } elseif ($x === ']' || $x === ')') {
            if (--$level === 0) {
                return false;
            }
        } elseif ($level === 1 && is_array($x) && $x[0] === T_CONSTANT_ENCAPSED_STRING && str_starts_with(trim($x[1], '\'"'), 'chatom')) {
            $arrow = next_code($tokens, $k + 1);
            if ($arrow !== null && is_array($tokens[$arrow]) && $tokens[$arrow][0] === T_DOUBLE_ARROW) {
                return true;
            }
        }
    }

    return false;
}

function first_arg_chatom(array $tokens, int $method): bool
{
    $p = next_code($tokens, $method + 1);
    $a = $p === null ? null : next_code($tokens, $p + 1);

    return $p !== null && $tokens[$p] === '(' && is_array($tokens[$a] ?? null) && $tokens[$a][0] === T_CONSTANT_ENCAPSED_STRING
        && str_starts_with(trim($tokens[$a][1], '\'"'), 'chatom');
}

/** Index of the closing ']' of `$app['config']` or `$this->app['config']` starting at variable $i. */
function config_dim_end(array $tokens, int $i): ?int
{
    $k = $i;
    if ($tokens[$i][1] === '$this') {
        $arrow = next_code($tokens, $i + 1);
        $prop = $arrow === null ? null : next_code($tokens, $arrow + 1);
        if (! (is_array($tokens[$arrow] ?? null) && $tokens[$arrow][0] === T_OBJECT_OPERATOR && is_array($tokens[$prop] ?? null) && $tokens[$prop][1] === 'app')) {
            return null;
        }
        $k = $prop;
    }
    $open = next_code($tokens, $k + 1);
    $key = $open === null ? null : next_code($tokens, $open + 1);
    $close = $key === null ? null : next_code($tokens, $key + 1);

    return $open !== null && $tokens[$open] === '[' && is_array($tokens[$key] ?? null) && trim($tokens[$key][1], '\'"') === 'config' && ($tokens[$close] ?? null) === ']'
        ? $close : null;
}

function add_import(string $src): string
{
    if (preg_match_all('/^use [^;(]+;\n/m', $src, $m, PREG_OFFSET_CAPTURE) && $m[0] !== []) {
        $last = end($m[0]);
        $at = $last[1] + strlen($last[0]);

        return substr($src, 0, $at).IMPORT."\n".substr($src, $at);
    }
    if (preg_match('/^(namespace [^;]+;\n|declare\(strict_types=1\);\n)/m', $src, $m, PREG_OFFSET_CAPTURE)) {
        $at = $m[0][1] + strlen($m[0][0]);

        return substr($src, 0, $at)."\n".IMPORT."\n".substr($src, $at);
    }

    return preg_replace('/^<\?php\n/', "<?php\n\n".IMPORT."\n", $src, 1) ?? $src;
}

$total = 0;
$files = 0;
foreach ($paths as $path) {
    $it = is_dir($path) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) : [new SplFileInfo($path)];
    $list = [];
    foreach ($it as $f) {
        if ($f->getExtension() === 'php' && ! str_contains($f->getPathname(), '__snapshots__') && ! str_contains($f->getPathname(), '/fixtures/')) {
            $list[] = $f->getPathname();
        }
    }
    sort($list);
    foreach ($list as $file) {
        $count = 0;
        $src = (string) file_get_contents($file);
        $new = rewrite($src, $count);
        if ($count > 0 && $new !== $src) {
            $files++;
            $total += $count;
            echo "{$file} {$count}\n";
            if (! $dry) {
                file_put_contents($file, $new);
            }
        }
    }
}
echo "total: {$total} rewrites in {$files} files".($dry ? ' (dry run)' : '')."\n";
