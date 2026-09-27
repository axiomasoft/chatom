<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * P09.4 architecture gates (ADR-0004). Scanners take a directory so mutation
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
        'Chatom\\Voice\\',
        'Chatom\\Webhooks\\',
        'Chatom\\Broadcasting\\',
        'Chatom\\Attachments\\',
        'Chatom\\Presence\\',
        'Chatom\\Search\\',
    ];

    /**
     * Implementer-public core prefixes (ADR-0004). A companion `use` outside
     * this list and outside the companion's own namespace is an L3 break.
     *
     * @var list<string>
     */
    public const IMPLEMENTER_PUBLIC_PREFIXES = [
        'Chatom\\Outbox\\',
        'Chatom\\Plugins\\',
        'Chatom\\Contracts\\',
        'Chatom\\Facades\\',
        'Chatom\\Enums\\',
        'Chatom\\Events\\',
        'Chatom\\Exceptions\\',
        'Chatom\\Models\\',
        'Chatom\\Http\\',
        'Chatom\\Panels\\',
        'Chatom\\Pipeline\\',
        'Chatom\\Schema\\',
        'Chatom\\Support\\',
        'Chatom\\Content\\',
        'Chatom\\Policies\\',
        'Chatom\\Data\\',
        'Chatom\\Services\\ChannelTypes\\',
        'Chatom\\Services\\Extensions\\',
        'Chatom\\Services\\Viewer\\',
        'Chatom\\Capabilities\\',
        'Chatom\\ChatManager',
        'Chatom\\Chatom',
        'Chatom\\ChatomServiceProvider',
    ];

    /** @var list<string> */
    public const IMPLEMENTER_PUBLIC_CLASSES = [
        'Chatom\\Services\\Members\\ReadReceiptService',
        'Chatom\\Operations\\ActorIdentity',
        'Chatom\\Audit\\Audits',
        'Chatom\\Telemetry\\Signals',
        'Chatom\\Diagnostics\\DoctorFinding',
    ];

    /**
     * Internal core prefixes companions must not import.
     *
     * @var list<string>
     */
    public const INTERNAL_CORE_PREFIXES = [
        'Chatom\\Repositories\\',
        'Chatom\\Operations\\',
        'Chatom\\Reactions\\',
        'Chatom\\Configuration\\',
        'Chatom\\Diagnostics\\',
        'Chatom\\Telemetry\\',
        'Chatom\\Audit\\',
        'Chatom\\Repair\\',
    ];

    /**
     * @var array<string, list<string>>
     */
    public const OWNED_TABLES = [
        'core' => [
            'chatom_outbox',
            'chatom_channels', 'chatom_members', 'chatom_messages', 'chatom_reactions',
            'chatom_mentions', 'chatom_pins', 'chatom_receipts', 'chatom_audit_records',
        ],
        'forum' => [
            'chatom_forum_topics', 'chatom_forum_categories', 'chatom_forum_tags',
            'chatom_forum_tag_groups', 'chatom_forum_tag_group_members',
            'chatom_forum_category_tag_rules', 'chatom_forum_topic_tags',
            'chatom_forum_message_votes', 'chatom_forum_message_vote_stats',
            'chatom_forum_flags', 'chatom_forum_moderation',
            'chatom_forum_search_document', 'chatom_forum_subscriptions',
        ],
        'poll' => [
            'chatom_poll_votes', 'chatom_poll_extensions',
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
        $allowed = [
            'packages/core/src/Capabilities/CapabilityCompiler.php',
            'packages/core/src/Console/Commands/MakePanelCommand.php',
            'packages/core/src/Http/Resources/AttachmentResource.php',
            'packages/core/src/Models/Messages/Message.php',
        ];
        $root = dirname(__DIR__, 3).'/';

        return array_values(array_filter(
            self::importHits($directory, self::COMPANION_PREFIXES),
            static function (string $hit) use ($allowed, $root): bool {
                [$file, $prefix] = explode(' references ', $hit, 2);
                $relative = str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;

                return $prefix !== 'Chatom\\Attachments\\' || ! in_array($relative, $allowed, true);
            },
        ));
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
                if (self::hasPrefix($fqcn, self::IMPLEMENTER_PUBLIC_PREFIXES)
                    || in_array($fqcn, self::IMPLEMENTER_PUBLIC_CLASSES, true)) {
                    continue;
                }

                if (! self::hasPrefix($fqcn, self::INTERNAL_CORE_PREFIXES)) {
                    continue;
                }

                if (! self::coreClassFileExists($coreSrc, $fqcn)) {
                    continue;
                }

                $hits[] = $file.' references '.$fqcn;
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
                if (str_contains($register, $token)) {
                    $hits[] = $file.' register() contains '.$token;
                }
            }
        }

        return $hits;
    }

    /**
     * @param  list<string>  $prefixes
     */
    private static function hasPrefix(string $fqcn, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($fqcn === rtrim($prefix, '\\') || str_starts_with($fqcn, $prefix)) {
                return true;
            }
        }

        return false;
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
