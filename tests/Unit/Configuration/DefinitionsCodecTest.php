<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;

enum P051CodecMode: string
{
    case Flat = 'flat';
}
final readonly class P051CodecValue
{
    public function __construct(public P051CodecMode $mode, public array $nested) {}
}
final class P051CodecLeaky
{
    public array $cache = [];

    public function __construct(public int $a) {}
}
it('round trips nested objects, enums and marker-like map keys losslessly', function (): void {
    $codec = new DefinitionsCodec;
    $value = new P051CodecValue(P051CodecMode::Flat, ['@c' => ['@a' => null], 'nested' => new P051CodecValue(P051CodecMode::Flat, [])]);
    $encoded = $codec->encode($value);
    expect($codec->decode($encoded))->toEqual($value)->and(var_export($encoded, true))->not->toContain('::__set_state');
});
it('refuses object state outside promoted constructor parameters', function (): void {
    (new DefinitionsCodec)->encode(new P051CodecLeaky(1));
})->throws(LogicException::class, 'P051CodecLeaky::$cache is not a constructor parameter');
it('refuses nested closures instead of losing executable state', function (): void {
    (new DefinitionsCodec)->encode(['closure' => static fn (): int => 1]);
})->throws(LogicException::class, 'cannot cache a value of type Closure');
it('round trips the compiled schema output', function (): void {
    $codec = new DefinitionsCodec;
    $compiled = (new SchemaCompiler)->compile(
        [new FixtureComponent],
        [new SchemaSpace('default', true, 'app', '', IdStrategy::Uuid7, 'chatom')],
        ['app' => 'sqlite::memory:@app'],
    );

    expect($codec->decode($codec->encode($compiled)))->toEqual($compiled);
});

it('rejects malformed cache envelopes so callers can recompile rather than hydrate invalid data', function (array $encoded): void {
    expect(fn () => (new DefinitionsCodec)->decode($encoded))->toThrow(LogicException::class);
})->with([
    'unknown enum' => [['@e' => 'MissingEnum', 'v' => 'flat']],
    'structured backing value' => [['@e' => P051CodecMode::class, 'v' => []]],
    'non-array payload' => [['@a' => false]],
    'unknown object' => [['@c' => 'MissingObject', 'a' => []]],
    'non-array arguments' => [['@c' => P051CodecValue::class, 'a' => null]],
]);
