<?php

declare(strict_types=1);

use Chatom\Channels\Internal\Models\DefaultChannel;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

final class P128ConfiguredChannel extends Channel
{
    public static function destroy($ids)
    {
        return parent::destroy($ids);
    }

    public static function extensionStatic(string $id): string
    {
        return 'extension:'.$id;
    }
}

it('forwards abstract model entry points to a configured subclass including real static methods', function (): void {
    ChatomConfig::override(['chatom.models.channel' => P128ConfiguredChannel::class]);

    expect(Channel::query()->getModel())->toBeInstanceOf(P128ConfiguredChannel::class)
        ->and(Channel::on('testing')->getModel()->getConnectionName())->toBe('testing')
        ->and(Channel::extensionStatic(id: 'named'))->toBe('extension:named');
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
