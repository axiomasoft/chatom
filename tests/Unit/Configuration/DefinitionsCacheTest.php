<?php

declare(strict_types=1);

use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Configuration\Internal\Services\DefinitionsCache;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Composer\InstalledVersions;

function p051CacheContext(string $env = 'testing'): CompileContext
{
    return new CompileContext($env, 'sqlite', ['sqlite'], null, false);
}
it('writes and hydrates definitions only for the same fingerprint and cache format', function (): void {
    $dir = sys_get_temp_dir().'/chatom-cache-'.bin2hex(random_bytes(8));
    $cache = new DefinitionsCache($dir.'/chatom.php');
    $definitions = new RuntimeDefinitions([], new SpaceRegistry, new CapabilityRegistry([]), str_repeat('a', 64), [], []);

    try {
        expect($cache->read('same'))->toBeNull();
        $cache->write($definitions, 'same');
        expect($cache->read('same'))->toEqual($definitions)->and($cache->read('other'))->toBeNull();
        file_put_contents($cache->path(), '<?php return ["format" => 0, "fingerprint" => "same"];');
        expect($cache->read('same'))->toBeNull();
        $cache->clear();
        expect(is_file($cache->path()))->toBeFalse();
    } finally {
        $cache->clear();
    }
});
it('fingerprints associative key and section order independently but retains list order, values and context', function (): void {
    $a = ['chatom' => ['a' => 1, 'b' => 2, 'list' => [1, 2]]];
    $b = ['chatom' => ['list' => [1, 2], 'b' => 2, 'a' => 1]];
    $fp = DefinitionsCache::fingerprint($a, [stdClass::class, DateTimeImmutable::class], p051CacheContext());
    expect(DefinitionsCache::fingerprint($b, [DateTimeImmutable::class, stdClass::class], p051CacheContext()))->toBe($fp)
        ->and(DefinitionsCache::fingerprint(['chatom' => ['a' => 2, 'b' => 2, 'list' => [1, 2]]], [stdClass::class, DateTimeImmutable::class], p051CacheContext()))->not->toBe($fp)
        ->and(DefinitionsCache::fingerprint($a, [stdClass::class, DateTimeImmutable::class], p051CacheContext('production')))->not->toBe($fp)
        ->and(DefinitionsCache::fingerprint(['chatom' => ['a' => 1, 'b' => 2, 'list' => [2, 1]]], [stdClass::class, DateTimeImmutable::class], p051CacheContext()))->not->toBe($fp);
});
it('refuses closures and objects in raw configuration instead of fingerprinting them as empty maps', function (mixed $value): void {
    DefinitionsCache::fingerprint(['chatom' => ['nested' => ['value' => $value]]], [], p051CacheContext());
})->with([fn (): array => [static fn (): int => 1], fn (): array => [new stdClass]])->throws(LogicException::class, 'not config-cache safe');
it('adds schema component inputs to the fingerprint and rejects the delivered cache formats', function (): void {
    $roots = ['chatom' => ['a' => 1]];
    $base = DefinitionsCache::fingerprint($roots, [stdClass::class], p051CacheContext());
    $withSchema = DefinitionsCache::fingerprint($roots, [stdClass::class], p051CacheContext(), [['id' => 'fixture', 'sources' => ['A' => 'h1']]]);

    expect(DefinitionsCache::FORMAT)->toBe(7)
        ->and($withSchema)->not->toBe($base)
        ->and(DefinitionsCache::fingerprint($roots, [stdClass::class], p051CacheContext(), [['id' => 'fixture', 'sources' => ['A' => 'h2']]]))->not->toBe($withSchema)
        ->and(DefinitionsCache::fingerprint($roots, [stdClass::class], p051CacheContext(), []))->toBe($base);
});
it('fingerprints connection identities and prefixes', function (): void {
    $base = DefinitionsCache::fingerprint([], [], p051CacheContext());
    $moved = new CompileContext('testing', 'sqlite', ['sqlite'], null, false, connectionIdentities: ['sqlite' => 'sqlite::memory:@sqlite']);
    $prefixed = new CompileContext('testing', 'sqlite', ['sqlite'], null, false, connectionPrefixes: ['sqlite' => 'p_']);

    expect(DefinitionsCache::fingerprint([], [], $moved))->not->toBe($base)
        ->and(DefinitionsCache::fingerprint([], [], $prefixed))->not->toBe($base);
});
it('writes the cache readable by other users according to the umask', function (): void {
    $dir = sys_get_temp_dir().'/chatom-cache-'.bin2hex(random_bytes(8));
    $cache = new DefinitionsCache($dir.'/chatom.php');
    $previous = umask(0022);

    try {
        $cache->write(new RuntimeDefinitions([], new SpaceRegistry, new CapabilityRegistry([]), str_repeat('a', 64), [], []), 'same');
        expect(fileperms($cache->path()) & 0777)->toBe(0644);
    } finally {
        umask($previous);
        $cache->clear();
    }
});
it('ignores a matching cache that no longer decodes against the installed code', function (): void {
    $dir = sys_get_temp_dir().'/chatom-cache-'.bin2hex(random_bytes(8));
    $cache = new DefinitionsCache($dir.'/chatom.php');
    mkdir($dir);
    file_put_contents($cache->path(), '<?php return '.var_export(['format' => DefinitionsCache::FORMAT, 'fingerprint' => 'same', 'definitions' => ['@c' => 'Chatom\\Missing\\Settings', 'a' => []]], true).';');

    try {
        expect($cache->read('same'))->toBeNull();
    } finally {
        $cache->clear();
    }
});
it('fingerprints the installed chatom package versions', function (): void {
    $versions = DefinitionsCache::codeVersions();

    expect($versions)->toHaveKey('axiomasoft/chatom')
        ->and($versions['axiomasoft/chatom'])->toBe(InstalledVersions::getVersion('axiomasoft/chatom').'@'.InstalledVersions::getReference('axiomasoft/chatom'))
        ->and(array_keys($versions))->each->toStartWith('axiomasoft/chatom');
});
