<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

/**
 * Independent package identity: split repo/name, per-package version, changelog
 * section and optional archive manifest. Publication is not part of this check.
 */
final class ReleasePackageIdentity
{
    /**
     * @param  array{
     *     split?: array<string, array<string, mixed>>,
     *     versions?: array<string, string>,
     *     changelogs?: array<string, string>,
     *     package_json?: array<string, string>,
     *     archives?: array<string, array{name?: string, version?: string}>
     * }  $overlay
     * @return list<string>
     */
    public static function problems(string $root, array $overlay = []): array
    {
        $split = json_decode((string) file_get_contents($root.'/split.json'), true, flags: JSON_THROW_ON_ERROR);
        $rootManifest = json_decode((string) file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $versions = $rootManifest['extra']['chatom']['packages'] ?? [];

        foreach ($overlay['split'] ?? [] as $prefix => $entry) {
            $split[$prefix] = array_replace($split[$prefix] ?? [], $entry);
        }

        foreach ($overlay['versions'] ?? [] as $slug => $version) {
            $versions[$slug] = $version;
        }

        $problems = [];

        foreach ($split as $prefix => $entry) {
            if (! is_string($prefix) || ! is_array($entry)) {
                $problems[] = 'split entry is not a package identity';

                continue;
            }

            $slug = basename($prefix);
            $repo = (string) ($entry['repo'] ?? '');
            $name = (string) ($entry['name'] ?? '');
            $expectedRepo = 'axiomasoft/chatom-'.$slug;
            $expectedName = 'axiomasoft/chatom'.($slug === 'core' ? '' : '-'.$slug);

            if ($prefix !== 'packages/'.$slug || $repo !== $expectedRepo || $name !== $expectedName) {
                $problems[] = $prefix.' split identity does not match the package slug';
            }

            $manifestPath = $root.'/'.$prefix.'/composer.json';
            $manifest = is_file($manifestPath)
                ? json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR)
                : [];

            if (($manifest['name'] ?? null) !== $name) {
                $problems[] = $prefix.' composer name does not match split.json';
            }

            $version = $versions[$slug] ?? null;

            if (! is_string($version) || self::semver($version) !== true) {
                $problems[] = $slug.' version is not an independent SemVer';

                continue;
            }

            $changelog = $overlay['changelogs'][$slug] ?? (is_file($root.'/'.$prefix.'/CHANGELOG.md')
                ? (string) file_get_contents($root.'/'.$prefix.'/CHANGELOG.md')
                : '');

            if (! str_contains($changelog, '## ['.$version.']')) {
                $problems[] = $slug.' changelog has no section for '.$version;
            }

            $packageJson = $root.'/'.$prefix.'/package.json';
            $packageVersion = $overlay['package_json'][$slug] ?? null;

            if ($packageVersion === null && is_file($packageJson)) {
                $decoded = json_decode((string) file_get_contents($packageJson), true, flags: JSON_THROW_ON_ERROR);
                $packageVersion = is_array($decoded) ? ($decoded['version'] ?? null) : null;
            }

            if ($packageVersion !== null && $packageVersion !== $version) {
                $problems[] = $slug.' package.json version does not match '.$version;
            }

            if (isset($overlay['archives'][$slug])) {
                $archive = $overlay['archives'][$slug];

                if (($archive['name'] ?? null) !== $name || ($archive['version'] ?? null) !== $version) {
                    $problems[] = $slug.' archive manifest does not match the package version';
                }
            }
        }

        sort($problems);

        return $problems;
    }

    private static function semver(string $version): bool
    {
        $number = '(?:0|[1-9][0-9]*)';
        $identifier = '(?:'.$number.'|[0-9]*[A-Za-z-][0-9A-Za-z-]*)';

        return preg_match('/^'.$number.'\.'.$number.'\.'.$number.'(?:-'.$identifier.'(?:\.'.$identifier.')*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/D', $version) === 1;
    }
}
