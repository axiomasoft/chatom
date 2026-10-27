<?php

declare(strict_types=1);

use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Documents\Data\NodeStateWrite;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Tests\Arch\Support\ApiSurface;

it('classifies operation authority and node owner writes as call SPI without changing host action contracts', function (): void {
    $surface = ApiSurface::fromRoot(dirname(__DIR__, 2));

    foreach ([AuthorizedChannel::class, NodeStateWrite::class] as $type) {
        expect($surface->classify($type))->toBe([
            'layer' => 'spi', 'kind' => 'call', 'since' => '1.0', 'error' => null,
        ]);
    }

    expect($surface->classify(GrantableAction::class)['kind'])->toBe('implement')
        ->and($surface->classify(ReferencePolicy::class)['kind'])->toBe('call');
});

it('classifies every public type and leaks nothing across layers or packages', function (): void {
    expect(ApiSurface::fromRoot(dirname(__DIR__, 2))->violations())->toBe([]);
});

it('reports every rule on the negative fixtures', function (): void {
    $root = __DIR__.'/fixtures/api';
    $prefix = 'Chatom\\Tests\\Fixtures\\Api\\';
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
    $surface = new ApiSurface($root, ['core' => $root.'/packages/core/src', 'forum' => $root.'/packages/forum/src'], $prefix);

    expect($surface->violations())->toBe(file($root.'/expected-violations.txt', FILE_IGNORE_NEW_LINES));
});

it('covers the testkit surface with marked types and a published manifest', function (): void {
    $root = dirname(__DIR__, 2);
    $types = array_filter(
        ApiSurface::fromRoot($root)->types(),
        static fn (array $owner, string $fqcn): bool => $owner['package'] === 'testkit' && ! ApiSurface::isInternal($fqcn),
        ARRAY_FILTER_USE_BOTH,
    );

    expect($types)->not->toBe([])
        ->and(is_file($root.'/packages/testkit/resources/contracts/php-api.json'))->toBeTrue();
});
