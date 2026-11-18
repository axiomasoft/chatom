<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Architecture gates (ADR-0004). Scanners take a directory so mutation
 * fixtures can be checked without touching the live tree.
 */
final class ArchitectureGateScanner
{
    /**
     * Companion root namespaces. Core must not import these (L1).
     *
     * @var list<string>
     */
    public const COMPANION_PREFIXES = [
        'Chatom\\Forum\\',
        'Chatom\\Poll\\',
        'Chatom\\VoiceMessage\\',
        'Chatom\\Webhooks\\',
        'Chatom\\Attachments\\',
    ];

    /**
     * Closed list of core modules (first namespace segment under Chatom\);
     * from the module map.
     *
     * @var list<string>
     */
    public const CORE_MODULES = [
        'Actors', 'Agents', 'Attributes', 'Audit', 'Authorization', 'Broadcasting', 'Capabilities', 'Channels', 'Configuration',
        'Diagnostics', 'Documents', 'Errors', 'Events', 'Facades', 'Http', 'Internal', 'Laravel', 'Members',
        'Mentions', 'Messages', 'Notifications', 'Operations', 'Outbox', 'Panels', 'Pins', 'Plugins', 'Presence',
        'Reactions', 'ReadState', 'Realtime', 'Repair', 'Retention', 'Schema', 'Search', 'Spaces', 'Storage', 'Support',
        'Telemetry',
    ];

    /**
     * Short names two adapter zones share on purpose: their FQCNs are frozen, and each factory is private to its zone.
     *
     * @var list<string>
     */
    public const SHARED_SHORT_NAMES = ['RedisDriverFactory'];

    /** @var list<string> */
    public const CORE_ROOT_FILES = ['ChatomServiceProvider.php', 'Chatom.php', 'ChatManager.php'];

    /**
     * A core namespace segment that companions must never import (L3).
     */
    public const INTERNAL_SEGMENT = '\\Internal\\';

    /**
     * @var array<string, list<string>>
     */
    public const OWNED_TABLES = [
        'core' => [
            'chatom_outbox', 'chatom_outbox_deliveries', 'chatom_agent_reply_slots', 'chatom_agent_reply_changes',
            'chatom_space_state', 'chatom_schema_registry',
            'chatom_channels', 'chatom_members', 'chatom_messages', 'chatom_reactions',
            'chatom_mentions', 'chatom_pins', 'chatom_receipts', 'chatom_audit_records',
        ],
        'forum' => [
            'chatom_forum_topics', 'chatom_forum_categories', 'chatom_forum_tags',
            'chatom_forum_tag_groups', 'chatom_forum_tag_group_members',
            'chatom_forum_category_tag_rules', 'chatom_forum_topic_tags',
            'chatom_forum_message_votes', 'chatom_forum_message_vote_stats',
            'chatom_forum_flags', 'chatom_forum_moderation',
            'chatom_forum_search_document', 'chatom_forum_search_projection_state', 'chatom_forum_subscriptions',
            'chatom_forum_member_trust', 'chatom_forum_topic_user_state',
        ],
        'poll' => [
            'chatom_poll_votes', 'chatom_polls',
        ],
        'attachments' => [
            'chatom_attachments',
        ],
        'webhooks' => ['chatom_webhook_endpoints', 'chatom_webhook_deliveries',
        ],
    ];

    /**
     * @var list<string>
     */
    public const REGISTER_FORBIDDEN = [
        'loadRoutesFrom',
        'loadMigrationsFrom',
        'loadViewsFrom',
        'loadTranslationsFrom',
        'Gate::',
        'Event::',
        'publishes(',
        'commands(',
    ];

    /**
     * @var list<string>
     */
    public const RESOURCE_IO = [
        'DB::',
        '::query(',
        '->save(',
        '->create(',
        '->update(',
        '->delete(',
        'Schema::',
    ];

    /**
     * @return list<string>
     */
    public static function companionImports(string $directory): array
    {
        return self::importHits($directory, self::COMPANION_PREFIXES);
    }

    /**
     * @return list<string>
     */
    public static function internalCoreImports(string $directory, string $coreSrc): array
    {
        $hits = [];

        foreach (self::phpFiles($directory) as $file) {
            $contents = (string) file_get_contents($file);

            if (preg_match_all('/\b(?:use|extends|implements)\s+(Chatom\\\\[A-Za-z0-9_\\\\]+)/', $contents, $matches) < 1) {
                continue;
            }

            foreach ($matches[1] as $fqcn) {
                if (! str_contains($fqcn, self::INTERNAL_SEGMENT) || ! self::coreClassFileExists($coreSrc, $fqcn)) {
                    continue;
                }

                $hits[] = $file.' references '.$fqcn;
            }
        }

        return $hits;
    }

    /**
     * Every core source file lives in a declared module (or is a root type), and
     * no two core types share a short name (the Reactions pilot bridges did).
     *
     * @param  list<string>  $modules
     * @param  list<string>  $rootFiles
     * @return list<string>
     */
    public static function moduleLayout(string $coreSrc, array $modules, array $rootFiles): array
    {
        $hits = [];
        $short = [];

        $files = self::phpFiles($coreSrc);
        sort($files);

        foreach ($files as $file) {
            $relative = substr($file, strlen($coreSrc) + 1);
            $first = explode('/', $relative)[0];

            if (! in_array($relative, $rootFiles, true) && ! in_array($first, $modules, true)) {
                $hits[] = $relative.' is outside the declared modules';
            }

            $short[basename($relative, '.php')][] = $relative;
        }

        foreach ($short as $name => $paths) {
            if (count($paths) > 1 && $name !== 'Chatom' && ! in_array($name, self::SHARED_SHORT_NAMES, true)) {
                sort($paths);
                $hits[] = $name.' is declared twice: '.implode(', ', $paths);
            }
        }

        return $hits;
    }

    /**
     * @param  list<string>  $foreignTables
     * @return list<string>
     */
    public static function foreignTableWrites(string $directory, array $foreignTables): array
    {
        $hits = [];

        foreach (self::phpFiles($directory) as $file) {
            $contents = (string) file_get_contents($file);

            foreach ($foreignTables as $table) {
                $quoted = preg_quote($table, '/');

                if (preg_match('/(?:Schema::table|DB::table|->from|->table)\(\s*[\'"]'.$quoted.'[\'"]/', $contents) === 1) {
                    $hits[] = $file.' writes '.$table;
                }
            }
        }

        return $hits;
    }

    /**
     * @return list<string>
     */
    public static function resourceIo(string $directory): array
    {
        $hits = [];

        foreach (self::phpFiles($directory) as $file) {
            if (! str_ends_with($file, 'Resource.php')) {
                continue;
            }

            $contents = (string) file_get_contents($file);

            foreach (self::RESOURCE_IO as $token) {
                if (str_contains($contents, $token)) {
                    $hits[] = $file.' contains '.$token;
                }
            }
        }

        return $hits;
    }

    /**
     * What a stage must not name: a row lock (`lockForUpdate`, `sharedLock`, `lock(true)`, `lock('for update')`, a raw
     * `for update`), a model's own query builder (`Model::query()`, `$class::query()`, `static::where()`, `->newQuery()`,
     * `->query()`) or a static model call that reaches the table, and the `DB` facade.
     */
    private const string STAGE_PERSISTENCE = '/->(?:lockForUpdate|sharedLock)\(|->lock\(\s*(?:\)|true|false|[\'"])|[\'"][^\'"\n]*\b(?i:for\s+(?:update|share)|lock\s+in\s+share\s+mode)\b|(?:\b[A-Z][A-Za-z]*|\$[A-Za-z_]\w*|static|self)::(?:query|where|whereKey|whereIn|find|findOrFail|first|firstOrCreate|updateOrCreate|create|insert|upsert|destroy|withTrashed|on)\(|->(?:newQuery|query)\(\)|\bDB::(?:table|select|statement|insert|update|delete|raw|unprepared)\(/';

    /**
     * Persistence reached from a stage: a pipeline stage leaves locks and model queries to its repository (a stage that
     * names `lockForUpdate`, `sharedLock` or a model's own query builder owns SQL it should not know). Files in
     * `$allowed` (paths relative to `$directory`) are the pre-existing carry-over, allowed explicitly.
     *
     * @param  list<string>  $allowed
     * @return list<string>
     */
    public static function stagePersistence(string $directory, array $allowed = []): array
    {
        $hits = [];

        foreach (self::phpFiles($directory) as $file) {
            $relative = ltrim(substr($file, strlen($directory)), '/');

            if (! str_contains($file, '/Internal/Pipeline/') || in_array($relative, $allowed, true)) {
                continue;
            }

            $contents = (string) file_get_contents($file);

            if (preg_match(self::STAGE_PERSISTENCE, $contents, $match) === 1) {
                $hits[] = $relative.' contains '.$match[0];
            }
        }

        return $hits;
    }

    /**
     * @return list<string>
     */
    public static function invalidRegister(string $directory): array
    {
        $hits = [];

        foreach (self::phpFiles($directory) as $file) {
            if (! str_ends_with($file, 'ServiceProvider.php')) {
                continue;
            }

            $contents = (string) file_get_contents($file);
            $register = self::methodBody($contents, 'register');

            if ($register === null) {
                continue;
            }

            foreach (self::REGISTER_FORBIDDEN as $token) {
                $found = str_ends_with($token, '::')
                    ? preg_match('/\b'.preg_quote($token, '/').'/', $register) === 1
                    : str_contains($register, $token);

                if ($found) {
                    $hits[] = $file.' register() contains '.$token;
                }
            }
        }

        return $hits;
    }

    private static function coreClassFileExists(string $coreSrc, string $fqcn): bool
    {
        $relative = str_replace('\\', '/', substr($fqcn, strlen('Chatom\\'))).'.php';

        return is_file($coreSrc.'/'.$relative);
    }

    /**
     * @param  list<string>  $prefixes
     * @return list<string>
     */
    private static function importHits(string $directory, array $prefixes): array
    {
        $hits = [];

        foreach (self::phpFiles($directory) as $file) {
            $contents = (string) file_get_contents($file);

            foreach ($prefixes as $prefix) {
                if (preg_match('/\b(use|extends|implements)\s+'.preg_quote($prefix, '/').'/', $contents) === 1) {
                    $hits[] = $file.' references '.$prefix;
                }
            }
        }

        return $hits;
    }

    /**
     * @return list<string>
     */
    private static function phpFiles(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private static function methodBody(string $contents, string $method): ?string
    {
        if (preg_match('/function\s+'.preg_quote($method, '/').'\s*\([^)]*\)\s*(?::\s*\w+\s*)?\{/', $contents, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $start = (int) $match[0][1] + strlen($match[0][0]);
        $depth = 1;
        $length = strlen($contents);

        for ($i = $start; $i < $length; $i++) {
            $char = $contents[$i];

            if ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;

                if ($depth === 0) {
                    return substr($contents, $start, $i - $start);
                }
            }
        }

        return substr($contents, $start);
    }
}
