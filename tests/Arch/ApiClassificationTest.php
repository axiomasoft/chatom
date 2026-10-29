<?php

declare(strict_types=1);

use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Documents\Data\NodeStateWrite;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\MessageVisibility;
use Chatom\Messages\ViewerProjection;
use Chatom\Tests\Arch\Support\ApiSurface;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\PublicBudget;
use PHPUnit\Framework\Assert;

require_once __DIR__.'/Support/PublicBudget.php';
require_once dirname(__DIR__).'/Fixtures/Api/PublicBudgetFixture.php';

it('rejects missing necessity unresolved evidence duplicates stale records and category evasion', function (string $case): void {
    [$base, $candidate, $record] = \Chatom\Tests\Fixtures\Api\publicBudgetFixture();
    $records = [$record];
    switch ($case) {
        case 'missing rationale': $records[0]['why_existing_api_cannot_serve'] = '';

            break;
        case 'missing caller': $records[0]['caller'] = 'missing/caller.php';

            break;
        case 'missing test': $records[0]['compatibility_test'] = 'missing/test.php';

            break;
        case 'missing selector': $records[0]['compatibility_test'] .= ' nonexistent selector';

            break;
        case 'duplicate': $records[] = $record;

            break;
        case 'stale': $candidate = $base;

            break;
        case 'unrecorded': $records = [];

            break;
        case 'wrong package': $records[0]['package'] = 'forum';

            break;
        case 'category downgrade': $records[0]['category'] = 'api';

            break;
        case 'annotation reclassification':
            $type = array_key_first($base['core']['types']);
            $candidate['core']['types'][$type]['layer'] = 'api';

            break;
        case 'required method disguised as optional':
            $type = array_key_first($base['core']['types']);
            $candidate = $base;
            $candidate['core']['types'][$type]['methods']['extra'] = 'extra(): void';
            $records[0]['symbol'] = $type.'::extra';
            $records[0]['manifest_symbol'] = '/types/'.$type.'/methods/extra';
            $records[0]['members'] = [];

            break;
    }
    expect(PublicBudget::violations($base, $candidate, $records, dirname(__DIR__, 2)))->not->toBeEmpty();
    ConformanceProofControl::verify('tests/Arch/ApiClassificationTest.php::rejects missing necessity unresolved evidence duplicates stale records and category evasion', 'public-budget/v1', ['findings' => PublicBudget::violations($base, $candidate, $records, dirname(__DIR__, 2)), 'outcome' => PublicBudget::violations($base, $candidate, $records, dirname(__DIR__, 2)) === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", PublicBudget::violations($base, $candidate, $records, dirname(__DIR__, 2)))], $this->dataName());

})->with(['missing rationale', 'missing caller', 'missing test', 'missing selector', 'duplicate', 'stale', 'unrecorded', 'wrong package', 'category downgrade', 'annotation reclassification', 'required method disguised as optional']);

/** @param array<string, array{signature: string, internal_types: list<string>, compatibility: string}> $retainedConstructors */
function apiFixtureSurface(array $retainedConstructors = []): ApiSurface
{
    $root = __DIR__.'/fixtures/api';
    $prefix = 'Chatom\\Tests\\Fixtures\\Api\\';
    static $registered = false;

    if (! $registered) {
        spl_autoload_register(static function (string $class) use ($root, $prefix): void {
            foreach ([$prefix.'Forum\\' => $root.'/packages/forum/src/', $prefix => $root.'/packages/core/src/'] as $ns => $dir) {
                if (str_starts_with($class, $ns)) {
                    $file = $dir.str_replace('\\', '/', substr($class, strlen($ns))).'.php';

                    if (is_file($file)) {
                        require_once $file;
                    }

                    return;
                }
            }
        });
        $registered = true;
    }

    return new ApiSurface($root, ['core' => $root.'/packages/core/src', 'forum' => $root.'/packages/forum/src'], $prefix, $retainedConstructors);
}

/** @return array{signature: string, internal_types: list<string>, compatibility: string} */
function apiRetainedFixtureEntry(): array
{
    return [
        'signature' => '__construct(\\Chatom\\Tests\\Fixtures\\Api\\Messages\\Internal\\Services\\MessageService $service, string $mode = \'default\')',
        'internal_types' => ['Chatom\\Tests\\Fixtures\\Api\\Messages\\Internal\\Services\\MessageService'],
        'compatibility' => 'Synthetic retained constructor: keep its exact published parameter contract.',
    ];
}

it('classifies operation authority and node owner writes as call SPI without changing host action contracts', function (): void {
    $surface = ApiSurface::fromRoot(dirname(__DIR__, 2));

    foreach ([AuthorizedChannel::class, NodeStateWrite::class] as $type) {
        Assert::assertSame([
            'layer' => 'spi', 'kind' => 'call', 'since' => '1.0', 'error' => null,
        ], $surface->classify($type));
    }

    Assert::assertSame('implement', $surface->classify(GrantableAction::class)['kind']);
    Assert::assertSame('call', $surface->classify(ReferencePolicy::class)['kind']);
});

it('classifies every public type and leaks nothing across layers or packages', function (): void {
    Assert::assertSame([], ApiSurface::fromRoot(dirname(__DIR__, 2))->violations());
});

it('reports every rule on the negative fixtures', function (): void {
    $root = __DIR__.'/fixtures/api';

    Assert::assertSame(file($root.'/expected-violations.txt', FILE_IGNORE_NEW_LINES), apiFixtureSurface()->violations());
});

it('retains only an exact constructor edge while methods properties and unlisted constructors still fail', function (): void {
    $type = 'Chatom\\Tests\\Fixtures\\Api\\Messages\\Data\\ConstructorLeak';
    $target = 'Chatom\\Tests\\Fixtures\\Api\\Messages\\Internal\\Services\\MessageService';
    $ordinary = apiFixtureSurface()->violations();
    $retained = apiFixtureSurface([$type => apiRetainedFixtureEntry()])->violations();

    Assert::assertSame(["R5 {$type} __construct() -> {$target} (internal)"], array_values(array_diff($ordinary, $retained)));
    Assert::assertSame([], array_diff($retained, $ordinary));
    foreach ([
        "R5 {$type} \$published -> {$target} (internal)",
        "R5 {$type} service() -> {$target} (internal)",
        "R5 Chatom\\Tests\\Fixtures\\Api\\Messages\\Data\\LeakyView __construct() -> {$target} (internal)",
    ] as $violation) {
        Assert::assertContains($violation, $retained);
    }
});

foreach ([
    'parameter renamed' => ['signature' => str_replace('$service', '$renamed', apiRetainedFixtureEntry()['signature'])],
    'parameter reordered' => ['signature' => '__construct(string $mode, \\Chatom\\Tests\\Fixtures\\Api\\Messages\\Internal\\Services\\MessageService $service)'],
    'parameter type changed' => ['signature' => str_replace('string $mode', '?string $mode', apiRetainedFixtureEntry()['signature'])],
    'parameter default changed' => ['signature' => str_replace("'default'", "'changed'", apiRetainedFixtureEntry()['signature'])],
    'extra dependency' => ['internal_types' => [...apiRetainedFixtureEntry()['internal_types'], 'Chatom\\Tests\\Fixtures\\Api\\Messages\\Internal\\Leaky']],
    'missing dependency' => ['internal_types' => []],
    'duplicate dependency' => ['internal_types' => [...apiRetainedFixtureEntry()['internal_types'], ...apiRetainedFixtureEntry()['internal_types']]],
    'no compatibility basis' => ['compatibility' => ' '],
] as $case => $override) {
    it('rejects a stale constructor record ('.$case.') and keeps its R5 violation', function () use ($override): void {
        $type = 'Chatom\\Tests\\Fixtures\\Api\\Messages\\Data\\ConstructorLeak';
        $entry = array_replace(apiRetainedFixtureEntry(), $override);
        $violations = apiFixtureSurface([$type => $entry])->violations();

        Assert::assertContains("R7 {$type} retained constructor no longer matches its compatibility record", $violations);
        Assert::assertContains("R5 {$type} __construct() -> Chatom\\Tests\\Fixtures\\Api\\Messages\\Internal\\Services\\MessageService (internal)", $violations);
    });
}

it('rejects records for a missing type a missing constructor and an API constructor', function (): void {
    $missing = 'Chatom\\Tests\\Fixtures\\Api\\Messages\\Data\\Removed';
    $internal = 'Chatom\\Tests\\Fixtures\\Api\\Messages\\Internal\\Services\\MessageService';
    $api = 'Chatom\\Tests\\Fixtures\\Api\\Messages\\Data\\LeakyView';
    $apiEntry = apiRetainedFixtureEntry();
    $apiEntry['signature'] = '__construct(\\'.$internal.' $service)';

    $violations = apiFixtureSurface([
        $missing => apiRetainedFixtureEntry(),
        $internal => apiRetainedFixtureEntry(),
        $api => $apiEntry,
    ])->violations();
    foreach ([
        "R7 {$missing} retained constructor is missing",
        "R7 {$internal} retained constructor no longer matches its compatibility record",
        "R7 {$api} retained constructor no longer matches its compatibility record",
        "R5 {$api} __construct() -> {$internal} (internal)",
    ] as $violation) {
        Assert::assertContains($violation, $violations);
    }
});

it('pins the four retained constructor records and seven edges to the unchanged published ABI', function (): void {
    $root = dirname(__DIR__, 2);
    $ledger = json_decode((string) file_get_contents($root.'/tests/Fixtures/Api/retained-spi-constructors.json'), true, flags: JSON_THROW_ON_ERROR);
    $manifest = json_decode((string) file_get_contents($root.'/packages/core/resources/contracts/php-api.json'), true, flags: JSON_THROW_ON_ERROR);
    $surface = ApiSurface::fromRoot($root);

    Assert::assertIsArray($ledger);
    Assert::assertSame('chatom.retained-spi-constructors/1', $ledger['schema']);
    Assert::assertNotSame('', $ledger['basis']);
    Assert::assertIsArray($ledger['constructors']);
    Assert::assertSame([
        'Chatom\\Audit\\AuditIntents', 'Chatom\\Outbox\\DeliveryWriter',
        'Chatom\\Search\\SearchProjectionSource', 'Chatom\\Search\\SearchProjectionWriter',
    ], array_keys($ledger['constructors']));
    Assert::assertIsArray($manifest);
    Assert::assertIsArray($manifest['types']);

    $edges = 0;
    foreach ($ledger['constructors'] as $type => $entry) {
        Assert::assertIsString($type);
        Assert::assertIsArray($entry);
        Assert::assertIsArray($entry['internal_types']);
        Assert::assertIsArray($manifest['types'][$type]);
        Assert::assertIsArray($manifest['types'][$type]['methods']);
        $constructor = new ReflectionMethod($type, '__construct');
        Assert::assertTrue($constructor->isPublic());
        Assert::assertSame($manifest['types'][$type]['methods']['__construct'], $entry['signature']);
        Assert::assertNotSame('', $entry['compatibility']);
        $edges += count($entry['internal_types']);
        foreach ($entry['internal_types'] as $target) {
            Assert::assertIsString($target);
            Assert::assertContains(['__construct()', $target], $surface->referencedTypes($type));
            Assert::assertTrue(ApiSurface::isInternal($target));
            Assert::assertSame('none', $surface->classify($target)['layer']);
            Assert::assertArrayNotHasKey($target, $manifest['types']);
        }
    }
    Assert::assertSame(7, $edges);
});

it('covers the testkit surface with marked types and a published manifest', function (): void {
    $root = dirname(__DIR__, 2);
    $types = array_filter(
        ApiSurface::fromRoot($root)->types(),
        static fn (array $owner, string $fqcn): bool => $owner['package'] === 'testkit' && ! ApiSurface::isInternal($fqcn),
        ARRAY_FILTER_USE_BOTH,
    );

    Assert::assertNotSame([], $types);
    Assert::assertFileExists($root.'/packages/testkit/resources/contracts/php-api.json');
});

it('announces retained host model adapters with versioned markers and migration successors', function (): void {
    $root = dirname(__DIR__, 2);
    $changelog = (string) file_get_contents($root.'/packages/core/CHANGELOG.md');
    $upgrade = (string) file_get_contents($root.'/docs/upgrade.md');
    $surfaces = [
        [MessageLookup::class, null, 'MessageSnapshotReader'],
        [ChannelLookup::class, null, 'ChannelSnapshotReader'],
        [MessageVisibility::class, null, 'ViewerMessageReader'],
        [ViewerProjection::class, null, 'MessageViewerProjection'],
        [MessageContributor::class, 'hydrate', 'MessageViewContributor'],
        [ResolvesChatomHttp::class, 'viewableChannelIds', 'ChannelListingScope'],
    ];
    $firstLine = static function (string $text, string $needle): ?string {
        foreach (explode("\n", $text) as $line) {
            if (str_contains($line, $needle)) {
                return trim($line);
            }
        }

        return null;
    };
    $announcements = [];
    foreach ($surfaces as [$type, $method, $successor]) {
        $reflection = $method === null ? new ReflectionClass($type) : new ReflectionMethod($type, $method);
        $announcements[$type.($method === null ? '' : '::'.$method)] = ['marker' => $firstLine((string) $reflection->getDocComment(), '@deprecated'),
            'changelog' => $firstLine($changelog, $successor), 'upgrade' => $firstLine($upgrade, $successor)];
        Assert::assertStringContainsString('@deprecated 1.0 '.$successor, (string) $reflection->getDocComment());
        Assert::assertStringContainsString($successor, $changelog);
        Assert::assertStringContainsString($successor, $upgrade);
        Assert::assertStringContainsString((new ReflectionClass($type))->getShortName(), $changelog);
    }
    Assert::assertStringContainsString('[1.0.0] - Unreleased', $changelog);
    Assert::assertStringContainsString('Removal is **not scheduled**', $upgrade);
    Assert::assertStringContainsString('released 1.x minor', $upgrade);
    $missing = array_keys(array_filter($announcements, static fn (array $row): bool => in_array(null, $row, true)));
    ConformanceProofControl::verify('tests/Arch/ApiClassificationTest.php::announces retained host model adapters with versioned markers and migration successors', 'api-deprecation-announcements/v1',
        ['announcements' => $announcements, 'release' => $firstLine($changelog, '[1.0.0] - Unreleased'), 'removal' => $firstLine($upgrade, 'Removal is **not scheduled**'),
            'minor' => $firstLine($upgrade, 'released 1.x minor'), 'outcome' => $missing === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $missing)], $this->dataName() === '' ? null : $this->dataName());
});
