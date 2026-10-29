<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

/** The retained distribution names are a product contract, independent of today's manifests. */
final class ConformanceIdentityControl
{
    public const VERSION = 'distribution-identity/v1';

    public const PACKAGES = [
        'attachments' => ['chatom-attachments', 'Chatom\\Attachments\\', true],
        'core' => ['chatom', 'Chatom\\', true],
        'forum' => ['chatom-forum', 'Chatom\\Forum\\', true],
        'poll' => ['chatom-poll', 'Chatom\\Poll\\', true],
        'testkit' => ['chatom-testkit', 'Chatom\\Testkit\\', true],
        'voice-message' => ['chatom-voice-message', 'Chatom\\VoiceMessage\\', true],
        'webhooks' => ['chatom-webhooks', 'Chatom\\Webhooks\\', false],
    ];

    public static function sources(string $root): array
    {
        $sources = ['split.json' => conformanceReadJson($root.'/split.json')];
        foreach (self::PACKAGES as $owner => [, , $npm]) {
            $sources['packages/'.$owner.'/composer.json'] = conformanceReadJson($root.'/packages/'.$owner.'/composer.json');

            if ($npm) {
                $sources['packages/'.$owner.'/package.json'] = conformanceReadJson($root.'/packages/'.$owner.'/package.json');
            }
        }

        return $sources;
    }

    public static function core(array $sources): array
    {
        $manifest = $sources['packages/core/composer.json'] ?? [];
        $findings = [];
        foreach ([
            'IDENTITY_COMPOSER_NAME' => ($manifest['name'] ?? null) === 'axiomasoft/chatom',
            'IDENTITY_PHP_NAMESPACE' => ($manifest['autoload']['psr-4'] ?? null) === ['Chatom\\' => 'src/'],
            'IDENTITY_REPLACEMENT' => ($manifest['replace'] ?? []) === [],
            'IDENTITY_GITHUB_ORGANISATION' => ($manifest['homepage'] ?? null) === 'https://github.com/axiomasoft/chatom'
                && ($manifest['support']['source'] ?? null) === 'https://github.com/axiomasoft/chatom'
                && ($manifest['support']['issues'] ?? null) === 'https://github.com/axiomasoft/chatom/issues',
        ] as $diagnostic => $valid) {
            if (! $valid) {
                $findings[] = $diagnostic.' packages/core/composer.json';
            }
        }

        return $findings;
    }

    public static function distribution(array $sources): array
    {
        $findings = self::core($sources);
        $split = $sources['split.json'] ?? [];
        $expectedPaths = array_map(static fn (string $owner): string => 'packages/'.$owner, array_keys(self::PACKAGES));

        if (array_diff(array_keys($split), $expectedPaths) !== [] || array_diff($expectedPaths, array_keys($split)) !== []) {
            $findings[] = 'IDENTITY_SPLIT_PACKAGES split.json';
        }
        foreach (self::PACKAGES as $owner => [$name, $namespace, $npm]) {
            $path = 'packages/'.$owner;
            $manifest = $sources[$path.'/composer.json'] ?? [];

            if (($manifest['name'] ?? null) !== 'axiomasoft/'.$name) {
                $findings[] = 'IDENTITY_COMPOSER_NAME '.$path.'/composer.json';
            }

            if (($manifest['autoload']['psr-4'] ?? null) !== [$namespace => 'src/']) {
                $findings[] = 'IDENTITY_PHP_NAMESPACE '.$path.'/composer.json';
            }

            if (($manifest['replace'] ?? []) !== []) {
                $findings[] = 'IDENTITY_REPLACEMENT '.$path.'/composer.json';
            }

            if ($npm && ($sources[$path.'/package.json']['name'] ?? null) !== '@axiomasoft/'.$name) {
                $findings[] = 'IDENTITY_NPM_SCOPE '.$path.'/package.json';
            }
            $repository = 'axiomasoft/'.($owner === 'core' ? 'chatom-core' : $name);

            if (($split[$path]['repo'] ?? null) !== $repository || ($split[$path]['name'] ?? null) !== 'axiomasoft/'.$name) {
                $findings[] = 'IDENTITY_SPLIT_REPOSITORY '.$path;
            }
        }

        return array_values(array_unique($findings));
    }
}
