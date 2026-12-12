<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;

/**
 * Glossary v1 gate: retired names must not reappear anywhere in shipped
 * code, contracts, clients or docs. Data: tests/Arch/glossary-forbidden.json.
 */
final class GlossaryScanner
{
    // The archived review patch preserves historical and removed text byte for byte.
    // Exclude only that evidence file; sibling artifacts and current product files remain scanned.
    private const SKIP = '#(^|/)(vendor|node_modules|dist|build|art|\.playwright-mcp|test-results|playwright-report|blob-report|\.playwright|vendor\.broken-source|\.git|\.phpunit\.cache|plans|audits|planning|storage|var)(/|$)|^(\.(claude|codex|gemini)/|AGENTS\.md$)|(^(bench/(results|k6/out|baselines/local)|old)(/|$))|(^|/)CHANGELOG\.md$|^docs/(upgrade|comparison)\.md$|\.bak$|^tests/Golden/rename-map\.json$|^tests/Fixtures/Api/baseline-[0-9a-f]+/|^tests/Arch/glossary-forbidden\.json$|^tests/Arch/fixtures/glossary/|^artifacts/architecture/p5-1/candidate\.diff$|\.(png|jpe?g|gif|svg|ico|woff2?|ttf|webp|mp3|ogg|wav|zip|gz|phar|lock)$#';

    /**
     * @param  array{forbidden: list<array{id: string, regex: list<string>, use: string}>, allow: list<array{path: string, regex: string, reason: string}>, preserve: list<array{rule: string, path: string, contains: string, term: string}>}  $data
     * @return list<string> "<path>:<line> <id> <match> (use <term>)"
     */
    public static function scan(string $root, array $data): array
    {
        $hits = [];
        $root = rtrim($root, '/');
        $ignored = self::ignoredEvidence($root);
        $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            $directory,
            static function (SplFileInfo $file) use ($root, $ignored): bool {
                $path = substr($file->getPathname(), strlen($root) + 1);

                return ! $file->isLink() && ! isset($ignored[$path]) && preg_match(self::SKIP, $path) !== 1;
            },
        ));

        foreach ($files as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);

            if (! $file->isFile() || preg_match(self::SKIP, $relative) === 1) {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());

            if (str_contains($contents, "\0")) {
                continue;
            }
            $lines = explode("\n", $contents);

            foreach ($data['forbidden'] as $rule) {
                $preserve = array_values(array_filter($data['preserve'], static fn (array $entry): bool => $entry['rule'] === $rule['id'] && $entry['path'] === $relative));
                foreach ($rule['regex'] as $regex) {
                    foreach ($lines as $i => $line) {
                        $line = self::preserve($preserve, $rule['id'], $relative, $line);

                        if (preg_match($regex, $line, $m) !== 1 || self::allowed($data['allow'], $relative, $line)) {
                            continue;
                        }
                        $hits[] = sprintf('%s:%d %s %s (use %s)', $relative, $i + 1, $rule['id'], $m[0], $rule['use']);
                    }
                }
            }
        }
        sort($hits);

        return $hits;
    }

    /** @return array<string, true> */
    private static function ignoredEvidence(string $root): array
    {
        if (! file_exists($root.'/.git')) {
            return [];
        }

        // Skip private runner outputs and local tool state only when Git ignores them.
        // Tracked files and ignored product sources remain subject to the same rules.
        $git = new Process(['git', 'ls-files', '-z', '--others', '--ignored', '--exclude-standard', '--directory'], $root);
        $ignored = [];
        foreach (explode("\0", $git->mustRun()->getOutput()) as $path) {
            if (preg_match('~(?:^artifacts|(?:^|/)\.(?:agents|ai|claude|codex|cursor|gemini|grok|serena|skm|swissknife|swissknifeman|windsurf))(/|$)~', $path) === 1) {
                $ignored[rtrim($path, '/')] = true;
            }
        }

        return $ignored;
    }

    /** @param list<array{rule: string, path: string, contains: string, term: string}> $entries */
    private static function preserve(array $entries, string $rule, string $path, string $line): string
    {
        foreach ($entries as $entry) {
            if ($entry['rule'] !== $rule || $entry['path'] !== $path || ! str_contains($line, $entry['contains'])) {
                continue;
            }
            $regex = '/(?<![A-Za-z0-9_\\-])'.preg_quote($entry['term'], '/').'(?![A-Za-z0-9_]|-(?!>))/';
            $masked = (string) preg_replace($regex, '__PRESERVEDTERM__', $entry['contains']);
            $line = str_replace($entry['contains'], $masked, $line);
        }

        return $line;
    }

    /** @param list<array{path: string, regex: string, reason: string}> $allow */
    private static function allowed(array $allow, string $path, string $line): bool
    {
        foreach ($allow as $entry) {
            if ($entry['path'] === $path && preg_match($entry['regex'], $line) === 1) {
                return true;
            }
        }

        return false;
    }
}
