<?php

declare(strict_types=1);

use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortOtherContributor;
use Chatom\Tests\Fixtures\Composition\PortViewContributor;
use Chatom\Tests\Fixtures\Composition\WithPortContributors;
use Chatom\Tests\Fixtures\Files\MessageRows;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../../Fixtures/Composition/PortContributors.php';

uses(RefreshDatabase::class, WithPortContributors::class);

beforeEach(function (): void {
    PortViewContributor::$calls = [];
    PortViewContributor::$fields = ['fixture_badge' => 'gold'];
    PortOtherContributor::$fields = [];
});

it('rejects reachable mutable objects in snapshot documents', function (): void {
    expect(fn () => new MessageDocument(1, [['attrs' => ['mutable' => new stdClass]]]))
        ->toThrow(InvalidArgumentException::class);
});

it('returns detached snapshots in caller order with missing and duplicate ids omitted', function (): void {
    $first = MessageRows::message();
    $second = MessageRows::message('dddddddd-dddd-7ddd-dddd-dddddddddddd');
    $reader = app(MessageSnapshotReader::class);
    $space = SpaceId::from('default');
    $ids = [
        MessageId::from($second->getKey()), MessageId::from('not-a-uuid'),
        MessageId::from('ffffffff-ffff-7fff-8fff-ffffffffffff'),
        MessageId::from($first->getKey()), MessageId::from($second->getKey()),
    ];
    $snapshots = $reader->findMany($space, $ids);
    expect(array_map(fn ($snapshot) => $snapshot->id->value, $snapshots))->toBe([$second->getKey(), $first->getKey()]);
    $first->update(['body' => 'changed']);
    expect($snapshots[1]->body)->toBe('with files')
        ->and(fn () => $snapshots[1]->body = 'mutation')->toThrow(Error::class)
        ->and($reader->findMany($space, []))->toBe([]);
    $second->delete();
    expect($reader->find($space, MessageId::from($second->getKey())))->toBeNull();
});

it('keeps channel snapshots detached and excludes deleted channels', function (): void {
    $message = MessageRows::message();
    $reader = app(ChannelSnapshotReader::class);
    $space = SpaceId::from('default');
    $id = ChannelId::from($message->channel_id);
    $snapshot = $reader->find($space, $id);
    $missing = ChannelId::from('not-a-uuid');
    expect($snapshot->id)->toEqual($id)->and($snapshot->space)->toEqual($space)
        ->and($reader->find($space, $missing))->toBeNull()
        ->and($reader->findMany($space, [$missing, $id, $id]))->toEqual([$snapshot]);
    $message->channel()->firstOrFail()->delete();
    expect($reader->find($space, $id))->toBeNull()->and($snapshot->id)->toEqual($id);
});

it('retains the contributor implement ABI without new mandatory methods', function (): void {
    expect(array_map(fn (ReflectionMethod $method) => $method->name, (new ReflectionClass(MessageContributor::class))->getMethods()))
        ->toBe(['key', 'sendRules', 'contentKey', 'fromValidated']);
});

it('hydrates immutable snapshots once per page and rejects reserved or colliding owned fields', function (): void {
    $a = MessageRows::message();
    $b = MessageRows::message('dddddddd-dddd-7ddd-dddd-dddddddddddd');
    $space = app(SpaceDefinitions::class)->default();
    $mapper = app(MessageViewMapper::class);
    $views = $mapper->mapMany([$a, $b], $space);
    expect(PortViewContributor::$calls)->toHaveCount(1)
        ->and(PortViewContributor::$calls[0][1])->toHaveCount(2)
        ->and($views[$a->getKey()]->contributions)->toBe(['fixture_badge' => 'gold']);
    PortOtherContributor::$fields = ['fixture_badge' => 'collision'];
    expect(fn () => $mapper->mapMany([$a], $space))->toThrow(LogicException::class, 'undeclared field fixture_badge');
    PortOtherContributor::$fields = [];
    PortViewContributor::$fields = ['nodes' => []];
    expect(fn () => $mapper->mapMany([$a], $space))->toThrow(LogicException::class, 'undeclared field nodes');
});
