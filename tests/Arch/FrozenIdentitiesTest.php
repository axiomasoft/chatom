<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\FrozenIdentityTestCase;
use Chatom\Tests\Arch\Support\IdentityExtractor;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Arch\Support\StoredIdentities;

uses(FrozenIdentityTestCase::class);

require_once dirname(__DIR__, 2).'/scripts/architecture-conformance.php';
require_once __DIR__.'/Support/ConformanceProofControl.php';

/**
 * tests/Fixtures/Identities freezes the identities a release must not change: commands, config keys, publish tags,
 * plugin/node/component ids, wrapper basenames, routes, wire keys, error codes, stored enum values and npm subpaths.
 * The fixture follows the code on HEAD. A divergence is either an unintended identity change (fix the code) or an
 * approved phase change (move the identity to `unfrozen` with its status, or record the new value in the same commit).
 */
it('keeps every frozen identity identical to the code', function (): void {
    $root = dirname(__DIR__, 2);
    $extracted = (new IdentityExtractor($this->app, $root))->extract();
    $files = glob($root.'/tests/Fixtures/Identities/*.json') ?: [];
    $sections = array_map(static fn (string $file): string => basename($file, '.json'), $files);
    sort($sections);
    $expected = array_keys($extracted);
    sort($expected);

    $problems = [];
    foreach ($files as $file) {
        $section = basename($file, '.json');
        $fixture = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $problems = [...$problems, ...IdentityExtractor::diff($section, $fixture, $extracted[$section])];
    }

    ConformanceProofControl::verify('tests/Arch/FrozenIdentitiesTest.php::keeps every frozen identity identical to the code',
        'frozen-identities/v1', ['sections' => $sections, 'extracted_sections' => $expected, 'findings' => $problems,
            'outcome' => $problems === [] && $sections === $expected ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $problems)]);
});

it('reports a mutated fixture as a divergence', function (): void {
    $root = dirname(__DIR__, 2);
    $extracted = (new IdentityExtractor($this->app, $root))->extract();
    $load = static fn (string $section): array => json_decode((string) file_get_contents($root."/tests/Fixtures/Identities/{$section}.json"), true, flags: JSON_THROW_ON_ERROR);

    $observations = ['unchanged_commands' => IdentityExtractor::diff('commands', $load('commands'), $extracted['commands'])];

    $renamed = $load('commands');
    $options = $renamed['vocabularies']['commands']['frozen']['chatom:schema:sync'];
    unset($renamed['vocabularies']['commands']['frozen']['chatom:schema:sync']);
    $renamed['vocabularies']['commands']['frozen']['chatom:schema:synchronize'] = $options;
    $observations['renamed_command'] = IdentityExtractor::diff('commands', $renamed, $extracted['commands']);

    $changed = $load('routes');
    $changed['vocabularies']['routes']['frozen']['chatom.channels.index'] = 'GET rooms';
    $observations['changed_route'] = IdentityExtractor::diff('routes', $changed, $extracted['routes']);

    $dropped = $load('resources');
    $dropped['vocabularies']['node_slugs']['frozen'] = array_values(array_diff($dropped['vocabularies']['node_slugs']['frozen'], ['chatom.poll']));
    $observations['dropped_node'] = IdentityExtractor::diff('resources', $dropped, $extracted['resources']);

    $stale = $load('config');
    $stale['vocabularies']['keys']['unfrozen']['chatom-webhooks.removed'] = 'retired P2';
    $observations['stale_config'] = IdentityExtractor::diff('config', $stale, $extracted['config']);
    $findings = array_merge(...array_values(array_diff_key($observations, ['unchanged_commands' => true])));
    ConformanceProofControl::verify('tests/Arch/FrozenIdentitiesTest.php::reports a mutated fixture as a divergence',
        'frozen-identities/v1', [...$observations, 'outcome' => $findings === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $findings)]);
});

it('keeps first-party code from writing a class name into a type pointer', function (): void {
    $root = dirname(__DIR__, 2);
    $morph = (new IdentityExtractor($this->app, $root))->extract()['morph-sources'];

    // Eloquent morph relations persist the model class name unless a morph map is enforced; package code uses none.
    expect($morph['eloquent_morph_api'])->toBe([])
        // Shipped nodes keep snapshots, so no first-party node writes the source_type column. A consumer Reference/Both
        // node stores the source.type it is given verbatim (morph-sources.json notes): that is not covered here.
        ->and($morph['reference_nodes'])->toBe([]);
});

it('keeps HEAD only where Laravel did not derive it from GET', function (): void {
    $route = app('router')->getRoutes()->getByName('chatom.channels.store');
    $methods = $route->methods;
    $route->methods = [...$methods, 'HEAD'];

    try {
        $routes = (new IdentityExtractor($this->app, dirname(__DIR__, 2)))->extract()['routes']['routes'];
    } finally {
        $route->methods = $methods;
    }

    expect($routes['chatom.channels.store'])->toBe('POST|HEAD channels')
        ->and($routes['chatom.channels.index'])->toBe('GET channels');
});

it('keeps first-party row writers and schema free of deployment identities', function (): void {
    $sources = [];
    foreach (OwnersCatalogue::repository()->sourceRoots() as $root) {
        foreach (OwnersCatalogue::phpFiles($root) as $file) {
            $sources[substr($file, strlen(dirname(__DIR__, 2)) + 1)] = (string) file_get_contents($file);
        }
    }
    $findings = StoredIdentities::errors($sources);
    ConformanceProofControl::verify('tests/Arch/FrozenIdentitiesTest.php::keeps first-party row writers and schema free of deployment identities',
        'stored-identities/v1', ['findings' => $findings, 'outcome' => $findings === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $findings)]);
});

it('accepts protocol aliases in the actual Poll writer and rejects FQCN package and deployment pointers', function (): void {
    $root = dirname(__DIR__, 2);
    $file = 'packages/poll/src/Internal/Persistence/PollStateStore.php';
    $source = (string) file_get_contents($root.'/'.$file);
    $original = "'source_type' => \$type === '' ? null : \$type";
    $observations = ['injection_sites' => substr_count($source, $original)];
    foreach (["'chatom.poll'", "'user'", "'core'"] as $index => $valid) {
        $observations['valid_'.$index] = StoredIdentities::errors([$file => str_replace($original, "'source_type' => ".$valid, $source)]);
    }
    foreach (['PollExtension::class', "'Chatom\\\\Poll\\\\Models\\\\Internal\\\\PollExtension'", "'axiomasoft/chatom-poll'", "'release/2026-10-28'"] as $index => $invalid) {
        $observations['invalid_'.$index] = StoredIdentities::errors([$file => str_replace($original, "'source_type' => ".$invalid, $source)]);
    }
    $validFindings = [...$observations['valid_0'], ...$observations['valid_1'], ...$observations['valid_2']];
    ConformanceProofControl::verify('tests/Arch/FrozenIdentitiesTest.php::accepts protocol aliases in the actual Poll writer and rejects FQCN package and deployment pointers',
        'stored-identities/v1', [...$observations, 'outcome' => $validFindings === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $validFindings)]);
});

it('detects deployment columns and class defaults in an actual first-party schema step', function (): void {
    $file = 'packages/poll/src/Internal/Schema/Steps/V1/CreatePolls.php';
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/'.$file);
    $original = "\$table->string('source_type', 64)->nullable();";
    $observations = ['injection_sites' => substr_count($source, $original),
        'valid_alias' => StoredIdentities::errors([$file => str_replace($original, "\$table->string('source_type', 64)->default('chatom.poll');", $source)])];
    $findings = [];
    foreach (["\$table->string('source_type', 64)->default(PollExtension::class);", "\$table->string('package_name', 64);", "\$table->string('deployment_id', 64);"] as $index => $invalid) {
        $observations['invalid_'.$index] = StoredIdentities::errors([$file => str_replace($original, $invalid, $source)]);
        array_push($findings, ...$observations['invalid_'.$index]);
    }
    ConformanceProofControl::verify('tests/Arch/FrozenIdentitiesTest.php::detects deployment columns and class defaults in an actual first-party schema step',
        'stored-identities/v1', [...$observations, 'outcome' => $findings === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $findings)]);
});
