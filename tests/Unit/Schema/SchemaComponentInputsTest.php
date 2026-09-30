<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Schema\Internal\Services\SchemaComponentInputs;
use Chatom\Tests\Fixtures\Schema\ClosureComponent;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;
use Chatom\Tests\Fixtures\Schema\FixtureStep;

it('fingerprints component state, metadata and the source of the component and its steps', function (): void {
    $codec = new DefinitionsCodec;
    $payload = SchemaComponentInputs::fingerprintPayload([new FixtureComponent], $codec);

    expect($payload)->toHaveCount(1)
        ->and($payload[0]['id'])->toBe('fixture')
        ->and($payload[0]['tables'])->toBe(['fixture'])
        ->and($payload[0]['steps'])->toBe(['2026_10_01_000900_create_fixture' => FixtureStep::class])
        ->and($payload[0]['depends_on'])->toBe([])
        ->and(array_keys($payload[0]['sources']))->toBe([FixtureComponent::class, FixtureStep::class])
        ->and($payload[0]['sources'][FixtureStep::class])->toBe(hash_file('sha256', (new ReflectionClass(FixtureStep::class))->getFileName()))
        ->and($payload[0]['value'])->toBe($codec->encode(new FixtureComponent));
});

it('changes with component state and keeps registration order', function (): void {
    $codec = new DefinitionsCodec;
    $a = new FixtureComponent;
    $b = new FixtureComponent('other', ['other_t'], ['2026_10_01_000901_create_other' => FixtureStep::class]);

    expect(SchemaComponentInputs::fingerprintPayload([$a], $codec))->not->toBe(SchemaComponentInputs::fingerprintPayload([$b], $codec))
        ->and(array_column(SchemaComponentInputs::fingerprintPayload([$a, $b], $codec), 'id'))->toBe(['fixture', 'other'])
        ->and(array_column(SchemaComponentInputs::fingerprintPayload([$b, $a], $codec), 'id'))->toBe(['other', 'fixture']);
});

it('refuses a component holding a closure', function (): void {
    expect(fn () => SchemaComponentInputs::fingerprintPayload([new ClosureComponent(static fn (): bool => true)], new DefinitionsCodec))
        ->toThrow(LogicException::class);
});
