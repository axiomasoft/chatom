<?php

declare(strict_types=1);

/**
 * P05 design facts. Read-only, no dependencies (host PHP >= 8.3); run from the repository root:
 *
 *   php plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P05-design/scripts/p05-facts.php [--out=<dir>] [--tree=final]
 *
 * Default mode scans the pre-P02 tree (design time) and projects every hit onto post-P04 names:
 * file -> final FQCN via P04-design/facts/inventory-final.tsv, config key -> final key via KEY_RULES below.
 * `--tree=final` (execution time, after P04) scans the live tree and treats keys/files as already final.
 *
 * Outputs (<out>, default artifacts/P05-design/facts):
 *   config-reads.tsv    package, file, line, final_fqcn, kind, key, final_key, section, settings, item
 *   config-writes.tsv   (tests) file, line, kind, key, final_key, context
 *   config-leaves.tsv   every leaf key of every shipped config file -> final key -> section/settings
 *   bindings.tsv        provider file, line, method, abstract
 *   static-state.tsv    file, line, declaration
 *   summary.txt         counts (the numbers quoted in research/P05-design.md §3)
 */

$root = getcwd();
$plan = $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API';
$out = $plan.'/artifacts/P05-design/facts';
$final = false;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--out=')) {
        $out = substr($a, 6);
    }
    if ($a === '--tree=final') {
        $final = true;
    }
}
@mkdir($out, 0777, true);

/** pre-P02 key prefix -> final key prefix (P02.3/P02.4/P02.5, P03 S02/X01/V02, P04.2). First match wins. */
const KEY_RULES = [
    ['chatom.webhooks.', 'chatom-webhooks.'],
    ['chatom.table_names.webhook_', 'chatom-webhooks.table_names.webhook_'],
    ['chatom.models.webhook_', 'chatom-webhooks.models.webhook_'],
    ['chatom.attachments.', 'chatom-attachments.'],
    ['chatom.table_names.attachments', 'chatom-attachments.table_names.attachments'],
    ['chatom.models.attachment', 'chatom-attachments.models.attachment'],
    ['chatom.panels', 'chatom.spaces'],
    ['chatom.default_panel', 'chatom.default_space'],
    ['chatom.extensions', 'chatom.nodes'],
    ['chatom.user.resolver', 'chatom.actors.providers'],
    ['chatom.user.model', 'chatom.actors.user_model'],
    ['forum.panel', 'chatom-forum.space'],
    ['forum.', 'chatom-forum.'],
    ['voice.', 'chatom-voice-message.'],
    ['chatom-attachments.installed', '(removed P02.4)'],
];

/**
 * Normative final key prefix -> [section, settings object, item]. Longest prefix wins.
 * Names: core `Chatom\Configuration\Internal\Sections\*` / `…\Settings\*` unless marked (public) — research/P05-design.md §3.3.
 */
const SETTINGS_MAP = [
    'chatom.route.' => ['RouteSection', 'RouteSettings', 'P05.2'],
    'chatom.actors.' => ['ActorsSection', 'ActorSettings', 'P05.2'],
    'chatom.table_names.' => ['StorageSection', 'StorageSettings(public)', 'P05.2'],
    'chatom.models.' => ['StorageSection', 'StorageSettings(public)', 'P05.2'],
    'chatom.ids.' => ['StorageSection', 'StorageSettings(public)', 'P05.2'],
    'chatom.extra_data.' => ['StorageSection', 'StorageSettings(public)', 'P05.2'],
    'chatom.migrations.' => ['StorageSection', 'StorageSettings(public)', 'P05.2'],
    'chatom.drivers.' => ['DriversSection', 'DriverSettings(public)', 'P05.2'],
    'chatom.presence.' => ['PresenceSection', 'PresenceSettings', 'P05.2'],
    'chatom.pagination.' => ['PaginationSection', 'PaginationLimits(public)', 'P05.2'],
    'chatom.spaces' => ['SpacesSection', 'SpaceProviders', 'P05.2'],
    'chatom.default_space' => ['SpacesSection', 'SpaceProviders', 'P05.2'],
    'chatom.messages.' => ['MessagesSection', 'MessageLimits', 'P05.2'],
    'chatom.content_filters.' => ['ContentFiltersSection', 'ContentFilterSettings', 'P05.2'],
    'chatom.pipeline.' => ['PipelineSection', 'PipelineSettings', 'P05.2'],
    'chatom.channel_types' => ['ChannelTypesSection', 'ChannelTypeRegistry', 'P05.2'],
    'chatom.nodes' => ['NodesSection', 'ExtensionRegistry', 'P05.2'],
    'chatom.idempotency.' => ['(removed: dead config, D-P05-09)', '-', 'P05.2'],
    'chatom.operations.' => ['OperationsSection', 'OperationRecorders', 'P05.2'],
    'chatom.unsafe.' => ['UnsafeSection', 'UnsafeSettings', 'P05.4'],
    'chatom-webhooks.table_names.' => ['WebhooksSection', 'WebhookStorage', 'P05.3'],
    'chatom-webhooks.models.' => ['WebhooksSection', 'WebhookStorage', 'P05.3'],
    'chatom-webhooks.' => ['WebhooksSection', 'WebhookDeliveryPolicy', 'P05.3'],
    'chatom-attachments.' => ['AttachmentsSection', 'AttachmentSettings', 'P05.3'],
    'chatom-forum.' => ['ForumSection', 'ForumSettings', 'P05.3'],
    'chatom-voice-message.' => ['VoiceMessageSection', 'VoiceProbeSettings', 'P05.3'],
    'database.' => ['CompileContext', 'CompileContext / connection API', 'P05.2'],
    'auth.providers.users.model' => ['CompileContext', 'CompileContext::userModelFallback', 'P05.2'],
];

/** Support\Config getter -> pre-P02 key (P02 moves the webhook getters and attachmentsDisk to WebhooksConfig/AttachmentsConfig). */
const GETTERS = [
    'table' => 'chatom.table_names.*', 'model' => 'chatom.models.*', 'idStrategy' => 'chatom.ids.default',
    'extraDataEnabled' => 'chatom.extra_data.enabled', 'channelTypes' => 'chatom.channel_types', 'extensions' => 'chatom.extensions',
    'driver' => 'chatom.drivers.*', 'presenceTtl' => 'chatom.presence.*', 'attachmentsDisk' => 'chatom.attachments.disk',
    'webhookTimeout' => 'chatom.webhooks.timeout', 'webhookLeaseSeconds' => 'chatom.webhooks.lease_seconds',
    'webhookMaxAttempts' => 'chatom.webhooks.max_attempts', 'webhookBackoff' => 'chatom.webhooks.backoff',
    'webhookDisableAfterFailures' => 'chatom.webhooks.disable_after_failures', 'webhookRetentionDays' => 'chatom.webhooks.retention_days',
    'webhookReplayWindowSeconds' => 'chatom.webhooks.replay_window_seconds', 'webhookRotationWindowSeconds' => 'chatom.webhooks.rotation_window_seconds',
    'webhookMaxRedirects' => 'chatom.webhooks.max_redirects', 'webhookMaxBodyBytes' => 'chatom.webhooks.max_body_bytes',
    'messagesMaxNodes' => 'chatom.messages.max_nodes', 'messagesMaxContentBytes' => 'chatom.messages.max_content_bytes',
    'messagesMaxDepth' => 'chatom.messages.max_depth', 'paginationDefault' => 'chatom.pagination.default_limit',
    'paginationMax' => 'chatom.pagination.max_limit', 'routePrefix' => 'chatom.route.prefix', 'userResolver' => 'chatom.user.resolver',
    'userModel' => 'chatom.user.model', 'routeMiddleware' => 'chatom.route.middleware', 'pipeline' => 'chatom.pipeline.*',
    'panels' => 'chatom.panels', 'defaultPanel' => 'chatom.default_panel',
    // post-P03 names of the same getters (S02 Panel->Space) for --tree=final
    'spaces' => 'chatom.spaces', 'defaultSpace' => 'chatom.default_space',
];

/** Getter on a P02 companion config class -> key prefix; the key is prefix + snake_case(method). */
const COMPANION_GETTERS = ['WebhooksConfig' => 'chatom-webhooks.', 'AttachmentsConfig' => 'chatom-attachments.'];

$finalKey = static function (string $key) use ($final): string {
    if ($final) {
        return $key;
    }
    foreach (KEY_RULES as [$from, $to]) {
        if (str_starts_with($key, $from)) {
            return $to.substr($key, strlen($from));
        }
    }

    return $key;
};
$settingsFor = static function (string $key): array {
    $best = null;
    foreach (SETTINGS_MAP as $prefix => $target) {
        $k = rtrim($key, '*');
        if ((str_starts_with($k, $prefix) || $k === rtrim($prefix, '.')) && ($best === null || strlen($prefix) > strlen($best[0]))) {
            $best = [$prefix, $target];
        }
    }

    return $best[1] ?? ['?', '?', '?'];
};

// file (pre-P02 path) -> final FQCN
$fileToFqcn = [];
if (! $final) {
    foreach (array_slice(file($plan.'/artifacts/P04-design/facts/inventory-final.tsv', FILE_IGNORE_NEW_LINES), 1) as $line) {
        $c = explode("\t", $line);
        $fileToFqcn[$c[7]] = $c[0];
    }
}
$fqcnOf = static function (string $file) use ($final, $fileToFqcn): string {
    if (! $final) {
        return $fileToFqcn[$file] ?? '(not in inventory)';
    }
    $src = (string) file_get_contents($file);
    preg_match('/^namespace\s+([^;]+);/m', $src, $ns);
    preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $src, $cl);

    return ($ns[1] ?? '').'\\'.($cl[1] ?? basename($file, '.php'));
};

$phpFiles = static function (string $dir): array {
    if (! is_dir($dir)) {
        return [];
    }
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->getExtension() === 'php') {
            $files[] = $f->getPathname();
        }
    }
    sort($files);

    return $files;
};
$rel = static fn (string $p): string => ltrim(substr($p, strlen($root)), '/');
$isComment = static fn (string $l): bool => (bool) preg_match('#^\s*(\*|//|/\*)#', $l);

// 1. runtime config reads in packages/*/src
$reads = [];
foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) as $src) {
    $pkg = basename(dirname($src));
    foreach ($phpFiles($src) as $abs) {
        $file = $rel($abs);
        if (str_ends_with($file, 'Support/Config.php') || str_ends_with($file, 'Configuration/Config.php')) {
            continue; // the facade being deleted; its keys are covered through GETTERS
        }
        foreach (file($abs, FILE_IGNORE_NEW_LINES) as $i => $l) {
            if ($isComment($l)) {
                continue;
            }
            $hits = [];
            if (preg_match_all('/(?<![\w>:$])config\(\s*([\'"])([^\'"]+)\1/', $l, $m)) {
                foreach ($m[2] as $k) {
                    $hits[] = ['config()', $k];
                }
            }
            if (preg_match_all('/(?<![\w>:$])config\(\s*\[\s*([\'"])([^\'"]+)\1/', $l, $m)) {
                foreach ($m[2] as $k) {
                    $hits[] = ['config([]) write', $k];
                }
            }
            if (preg_match_all('/\[\'config\'\]->(get|set)\(\s*([\'"])([^\'"]+)\2/', $l, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    $hits[] = ["app[config]->{$x[1]}", $x[3]];
                }
            }
            if (preg_match_all('/make\(\'config\'\)->get\(\s*([\'"])([^\'"]+)\1/', $l, $m)) {
                foreach ($m[2] as $k) {
                    $hits[] = ['make(config)->get', $k];
                }
            }
            if (preg_match_all('/\b(Config|WebhooksConfig|AttachmentsConfig)::(\w+)\(\s*([\'"]?)([\w.]*)/', $l, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    [, $class, $method, , $arg] = $x;
                    $x = [$x[0], $method, $x[3], $arg];
                    $key = isset(COMPANION_GETTERS[$class])
                        ? COMPANION_GETTERS[$class].match ($method) {
                            'table' => 'table_names.*', 'model' => 'models.*',
                            default => strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $method)),
                        }
                        : (GETTERS[$method] ?? ('?'.$method));
                    if (str_ends_with($key, '*') && $x[3] !== '') {
                        $key = substr($key, 0, -1).$x[3];
                    }
                    $hits[] = ['Config::'.$x[1], $key];
                }
            }
            if (preg_match_all('/settingValue\(\s*\'([^\']+)\'/', $l, $m)) {
                foreach ($m[1] as $k) {
                    $hits[] = ['settingValue', 'chatom.'.$k];
                }
            }
            foreach ($hits as [$kind, $key]) {
                $fk = $finalKey($key);
                [$section, $settings, $item] = $settingsFor($fk);
                if ($pkg !== 'core' && $item === 'P05.2' && ! str_starts_with($fk, 'database.') && ! str_starts_with($fk, 'auth.')) {
                    $item = 'P05.3'; // a companion reading a core setting is migrated by the companion item
                } elseif ($pkg !== 'core') {
                    $item = 'P05.3';
                }
                $reads[] = [$pkg, $file, $i + 1, $fqcnOf($file), $kind, $key, $fk, $section, $settings, $item];
            }
        }
    }
}

// 2. test-time config writes
$writes = [];
$testDirs = array_merge([$root.'/tests'], glob($root.'/packages/*/tests', GLOB_ONLYDIR) ?: []);
foreach ($testDirs as $dir) {
    foreach ($phpFiles($dir) as $abs) {
        $file = $rel($abs);
        if (str_contains($file, '__snapshots__')) {
            continue;
        }
        $context = 'body';
        foreach (file($abs, FILE_IGNORE_NEW_LINES) as $i => $l) {
            if (preg_match('/function\s+(defineEnvironment|getEnvironmentSetUp|defineDatabaseMigrations|resolveApplicationConfiguration)\b/', $l)) {
                $context = 'pre-boot';
            } elseif (preg_match('/^\s*(it|test|beforeEach|afterEach|dataset)\(|function\s+\w+\(/', $l)) {
                $context = 'body';
            }
            $patterns = [
                'config([])' => '/(?<![\w>:$])config\(\s*\[\s*([\'"])((?:chatom|forum|voice)[^\'"]*)\1/',
                'config()->set' => '/config\(\)->set\(\s*([\'"])((?:chatom|forum|voice)[^\'"]*)\1/',
                'Config::set' => '/Config::set\(\s*([\'"])((?:chatom|forum|voice)[^\'"]*)\1/',
                '[config]->set' => '/\[\'config\'\]->set\(\s*([\'"])((?:chatom|forum|voice)[^\'"]*)\1/',
            ];
            foreach ($patterns as $kind => $re) {
                if (preg_match_all($re, $l, $m)) {
                    foreach ($m[2] as $k) {
                        $writes[] = [$file, $i + 1, $kind, $k, $finalKey($k), $context];
                    }
                }
            }
        }
    }
}

// 3. every leaf key of shipped config files
$leaves = [];
$walk = static function (array $a, string $prefix) use (&$walk, &$leaves, $finalKey, $settingsFor): void {
    foreach ($a as $k => $v) {
        $path = $prefix.'.'.$k;
        if (is_array($v) && $v !== [] && ! array_is_list($v) && ! in_array($path, ['chatom.table_names', 'chatom.models', 'chatom.ids.strategies'], true)) {
            $walk($v, $path);
            continue;
        }
        $fk = $finalKey($path);
        [$section, $settings] = $settingsFor($fk);
        $leaves[] = [$path, $fk, $section, $settings, is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : var_export($v, true)];
    }
};
foreach (glob($root.'/packages/*/config/*.php') as $cfg) {
    $key = basename($cfg, '.php');
    // env() is undefined outside Laravel: evaluate with a local shim returning the default.
    $code = preg_replace('/\benv\(\s*([\'"][^\'"]+[\'"])\s*,\s*/', '(fn($k,$d)=>$d)($1, ', (string) file_get_contents($cfg));
    $code = preg_replace('/\benv\(\s*([\'"][^\'"]+[\'"])\s*\)/', 'null', (string) $code);
    $tmp = tempnam(sys_get_temp_dir(), 'p05cfg');
    file_put_contents($tmp, $code);
    $walk(require $tmp, $key);
    unlink($tmp);
}

// 4. container bindings in providers
$bindings = [];
foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) as $src) {
    foreach ($phpFiles($src) as $abs) {
        if (! str_ends_with($abs, 'ServiceProvider.php')) {
            continue;
        }
        $lines = file($abs, FILE_IGNORE_NEW_LINES);
        foreach ($lines as $i => $l) {
            if (preg_match('/->(singleton|scoped|bind|instance|alias|singletonIf|bindIf|extend|when)\(\s*$/', $l, $m)) {
                $next = trim($lines[$i + 1] ?? '');
                $bindings[] = [$rel($abs), $i + 1, $m[1], rtrim($next, ',')];
            } elseif (preg_match('/->(singleton|scoped|bind|instance|alias|singletonIf|bindIf|extend|when)\(([^,)]+)/', $l, $m)) {
                $bindings[] = [$rel($abs), $i + 1, $m[1], trim($m[2])];
            }
        }
    }
}

// 5. static mutable state
$statics = [];
foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) as $src) {
    foreach ($phpFiles($src) as $abs) {
        foreach (file($abs, FILE_IGNORE_NEW_LINES) as $i => $l) {
            if (preg_match('/^\s*(?:(?:private|protected|public)\s+)?static\s+(?!function)(?!fn)[?\w|\\\\]*\s*\$\w+/', $l)
                || preg_match('/^\s*static\s+\$\w+/', $l)) {
                $statics[] = [$rel($abs), $i + 1, trim($l)];
            }
        }
    }
}

$write = static function (string $name, array $head, array $rows) use ($out): void {
    $fh = fopen($out.'/'.$name, 'w');
    fwrite($fh, implode("\t", $head)."\n");
    foreach ($rows as $r) {
        fwrite($fh, implode("\t", array_map('strval', $r))."\n");
    }
    fclose($fh);
};
$write('config-reads.tsv', ['package', 'file', 'line', 'final_fqcn', 'kind', 'key', 'final_key', 'section', 'settings', 'item'], $reads);
$write('config-writes.tsv', ['file', 'line', 'kind', 'key', 'final_key', 'context'], $writes);
$write('config-leaves.tsv', ['key', 'final_key', 'section', 'settings', 'default'], $leaves);
$write('bindings.tsv', ['provider', 'line', 'method', 'abstract'], $bindings);
$write('static-state.tsv', ['file', 'line', 'declaration'], $statics);

$count = static function (array $rows, int $col): array {
    $c = [];
    foreach ($rows as $r) {
        $c[$r[$col]] = ($c[$r[$col]] ?? 0) + 1;
    }
    ksort($c);

    return $c;
};
$unmapped = array_values(array_filter($leaves, static fn (array $r): bool => $r[2] === '?'));
$summary = [
    'reads' => count($reads),
    'reads_by_item' => $count($reads, 9),
    'reads_by_package' => $count($reads, 0),
    'read_files' => count(array_unique(array_column($reads, 1))),
    'writes' => count($writes),
    'writes_by_context' => $count($writes, 5),
    'write_files' => count(array_unique(array_column($writes, 0))),
    'leaves' => count($leaves),
    'unmapped_leaves' => array_column($unmapped, 0),
    'bindings' => count($bindings),
    'bindings_by_method' => $count($bindings, 2),
    'statics' => count($statics),
];
file_put_contents($out.'/summary.txt', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
echo json_encode($summary, JSON_UNESCAPED_SLASHES), "\n";
