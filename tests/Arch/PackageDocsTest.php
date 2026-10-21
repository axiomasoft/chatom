<?php

declare(strict_types=1);

dataset('chatom packages', fn (): array => array_map('basename', array_filter(glob(dirname(__DIR__, 2).'/packages/*', GLOB_ONLYDIR) ?: [], static fn (string $dir): bool => is_file($dir.'/composer.json'))));

it('ships a README with install, docs and changelog sections', function (string $package): void {
    $root = dirname(__DIR__, 2);
    $dir = $root.'/packages/'.$package;
    $composer = json_decode((string) file_get_contents($dir.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $readme = (string) @file_get_contents($dir.'/README.md');

    expect($readme)->toStartWith('# '.$composer['name']."\n")
        ->toContain("## Installation\n")
        ->toContain('composer require '.$composer['name'])
        ->toContain("## Documentation\n")
        ->toContain("## Changelog\n")
        ->toContain("## License\n");

    if (is_file($dir.'/package.json')) {
        $npm = json_decode((string) file_get_contents($dir.'/package.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($readme)->toContain('npm install '.$npm['name']);
    }

    if ($package !== 'core') {
        expect(is_file($dir.'/docs/index.md'))->toBeTrue("packages/{$package}/docs/index.md missing")
            ->and($readme)->toContain('docs/packages/'.$package.'/index.md');
    }
    $changelog = (string) @file_get_contents($dir.'/CHANGELOG.md');
    $rootComposer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $version = $rootComposer['extra']['chatom']['packages'][$package];

    expect($version)->toBeString()->not->toBeEmpty();
    expect($changelog)->toStartWith("# Changelog\n")->toContain("\n## [{$version}] - Unreleased\n");
})->with('chatom packages');
