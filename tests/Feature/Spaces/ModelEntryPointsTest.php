<?php

declare(strict_types=1);

use Chatom\Channels\Internal\Models\DefaultChannel;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

final class P128ConfiguredChannel extends Channel
{
    public static function destroy(mixed $ids): int
    {
        return parent::destroy($ids);
    }

    public static function extensionStatic(string $id): string
    {
        return 'extension:'.$id;
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeNamed(Builder $query, string $name): Builder
    {
        return $query->where('name', $name);
    }
}

it('forwards abstract model entry points to a configured subclass including real static methods', function (): void {
    ChatomConfig::override(['chatom.models.channel' => P128ConfiguredChannel::class]);

    expect(Channel::query()->getModel())->toBeInstanceOf(P128ConfiguredChannel::class)
        ->and(Channel::on('testing')->getModel()->getConnectionName())->toBe('testing')
        ->and(Channel::extensionStatic(id: 'named'))->toBe('extension:named');
});

it('forwards magic static queries to the configured model and hydrates its rows', function (string $model): void {
    ChatomConfig::override(['chatom.models.channel' => $model]);

    $channel = Channel::query()->create([
        'type' => 'group', 'name' => 'target', 'created_by_type' => 'user', 'created_by_id' => 'user-1',
    ]);

    foreach ([
        Channel::where('name', 'target')->firstOrFail(),
        Channel::find($channel->getKey()),
        Channel::first(),
        Channel::firstOrFail(),
        Channel::latest()->firstOrFail(),
    ] as $resolved) {
        expect($resolved)->toBeInstanceOf($model)
            ->and($resolved->getKey())->toBe($channel->getKey());
    }

    expect(Channel::where('name', 'missing')->exists())->toBeFalse()
        // A malformed key is a database error on PostgreSQL, so look up a well-formed key that has no row.
        ->and(Channel::find('01970524-0000-7000-8000-00000000ffff'))->toBeNull();
})->with([DefaultChannel::class, P128ConfiguredChannel::class]);

it('forwards a configured model local scope with named arguments', function (): void {
    ChatomConfig::override(['chatom.models.channel' => P128ConfiguredChannel::class]);

    $channel = Channel::query()->create([
        'type' => 'group', 'name' => 'target', 'created_by_type' => 'user', 'created_by_id' => 'user-1',
    ]);
    Channel::query()->create([
        'type' => 'group', 'name' => 'other', 'created_by_type' => 'user', 'created_by_id' => 'user-2',
    ]);

    $matches = Channel::named(name: 'target')->get();

    expect($matches)->toHaveCount(1)
        ->and($matches->first())->toBeInstanceOf(P128ConfiguredChannel::class)
        ->and($matches->first()->getKey())->toBe($channel->getKey());
});

it('preserves array, collection and positional ID destruction through both model entry points', function (string $form, string $entry): void {
    $ids = [];
    foreach (range(1, 3) as $index) {
        $ids[] = Channel::query()->create([
            'type' => 'group', 'created_by_type' => 'user', 'created_by_id' => 'user-'.$index,
        ])->getKey();
    }
    $count = match ($form) {
        'array' => $entry::destroy([$ids[0], $ids[1]]),
        'collection' => $entry::destroy(new Collection([$ids[0], $ids[1]])),
        'positional' => $entry::destroy($ids[0], $ids[1]),
    };

    expect($count)->toBe(2)->and(Channel::query()->count())->toBe(1)
        ->and(Channel::query()->firstOrFail()->getKey())->toBe($ids[2]);
})->with(['array', 'collection', 'positional'])->with([Channel::class, DefaultChannel::class]);
