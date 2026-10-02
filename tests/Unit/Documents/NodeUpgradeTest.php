<?php

declare(strict_types=1);

use Acme\Badge\BadgeNode;
use Acme\Badge\BrokenUpgrader;
use Acme\Badge\StepOne;
use Acme\Badge\StepTwo;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\NodeVersioning;
use Chatom\Documents\NodeDefinition;

require_once __DIR__.'/../../Fixtures/Documents/BadgeV2Node.php';

function badgeVersioning(): NodeVersioning
{
    return new NodeVersioning(badgeRegistry());
}

function badgeRegistry(): NodeRegistry
{
    return (new NodeRegistry)->with(
        BadgeNode::definition(),
        NodeDefinition::make('acme.steps')->version(3)->upgraders(StepOne::class, StepTwo::class),
        NodeDefinition::make('acme.broken')->version(2)->upgraders(BrokenUpgrader::class),
    );
}

/** @return array<string, mixed> */
function badgeAttrs(int $version): array
{
    return BadgeNode::node($version)['attrs'];
}

it('upgrades the worked example acme.badge v1 to v2 by renaming label to title', function (): void {
    $standing = badgeVersioning()->standing(badgeAttrs(1));

    expect($standing->status)->toBe('ok')
        ->and($standing->reason)->toBeNull()
        ->and($standing->version)->toBe(2)
        ->and($standing->data)->toBe(['title' => 'Gold'])
        ->and($standing->upgraded)->toBeTrue();
});

it('leaves a node of the current version as it is', function (): void {
    $standing = badgeVersioning()->standing(badgeAttrs(2));

    expect($standing->status)->toBe('ok')
        ->and($standing->version)->toBe(2)
        ->and($standing->data)->toBe(['title' => 'Gold'])
        ->and($standing->upgraded)->toBeFalse();
});

it('shows a node of a newer version as unknown with its stored data', function (): void {
    $standing = badgeVersioning()->standing(badgeAttrs(3));

    expect($standing->status)->toBe('unknown')
        ->and($standing->reason)->toBe('future_version')
        ->and($standing->version)->toBe(3)
        ->and($standing->data)->toBe(['title' => 'Gold'])
        ->and($standing->known())->toBeFalse();
});

it('shows an unregistered slug as unknown with its stored data', function (): void {
    $attrs = ['ext' => 'acme.gone', 'instanceId' => 'x', 'version' => 1, 'fallbackText' => '[gone]', 'data' => ['k' => 'v']];
    $standing = badgeVersioning()->standing($attrs);

    expect($standing->status)->toBe('unknown')
        ->and($standing->reason)->toBe('unregistered')
        ->and($standing->data)->toBe(['k' => 'v']);
});

it('shows a registered node with a version below one as unknown', function (): void {
    $standing = badgeVersioning()->standing([...badgeAttrs(2), 'version' => 0]);

    expect($standing->status)->toBe('unknown')
        ->and($standing->reason)->toBe('invalid_version');
});

it('runs every step from the stored version up to the current one, in order', function (): void {
    $attrs = ['ext' => 'acme.steps', 'instanceId' => 'x', 'version' => 1, 'fallbackText' => '[steps]', 'data' => []];

    expect(badgeVersioning()->standing($attrs)->data)->toBe(['steps' => ['one', 'two']])
        ->and(badgeVersioning()->standing([...$attrs, 'version' => 2])->data)->toBe(['steps' => ['two']]);
});

it('upgrades deterministically: the same input always yields the same data', function (): void {
    $first = badgeVersioning()->standing(badgeAttrs(1));
    $second = badgeVersioning()->standing(badgeAttrs(1));

    expect($second)->toEqual($first)
        ->and(badgeRegistry()->upgrade(BadgeNode::definition(), 1, ['label' => 'Gold']))->toBe(['title' => 'Gold']);
});

it('shows a node whose upgrader fails as unknown with reason upgrade_failed', function (): void {
    $attrs = ['ext' => 'acme.broken', 'instanceId' => 'x', 'version' => 1, 'fallbackText' => '[broken]', 'data' => ['k' => 'v']];
    $standing = badgeVersioning()->standing($attrs);

    expect($standing->status)->toBe('unknown')
        ->and($standing->reason)->toBe('upgrade_failed')
        ->and($standing->data)->toBe(['k' => 'v']);
});

it('reports a failing upgrader as a NodePayloadException from the registry', function (): void {
    badgeRegistry()->upgrade(NodeDefinition::make('acme.broken')->version(2)->upgraders(BrokenUpgrader::class), 1, []);
})->throws(NodePayloadException::class, 'upgrader Acme\\Badge\\BrokenUpgrader failed: boom');

it('upgrades the nodes of a whole document, nested ones included, and returns the upgraded attrs', function (): void {
    $document = new MessageDocument(MessageDocument::SCHEMA_VERSION, [
        BadgeNode::node(1, 'b-1', 'Gold'),
        ['type' => 'paragraph', 'content' => [
            ['type' => 'link', 'attrs' => ['href' => 'https://chatom.dev'], 'content' => [BadgeNode::node(1, 'b-2', 'Silver')]],
            BadgeNode::node(2, 'b-3', 'Bronze'),
        ]],
    ]);

    [$upgraded, $failed, $attrs] = badgeVersioning()->upgradeDocument($document);

    expect($failed)->toBe([])
        ->and($upgraded->content[0]['attrs']['version'])->toBe(2)
        ->and($upgraded->content[0]['attrs']['data'])->toBe(['title' => 'Gold'])
        ->and($upgraded->content[1]['content'][0]['content'][0]['attrs']['data'])->toBe(['title' => 'Silver'])
        ->and($upgraded->content[1]['content'][1])->toBe(BadgeNode::node(2, 'b-3', 'Bronze'))
        ->and(array_column($attrs, 'instanceId'))->toBe(['b-1', 'b-2'])
        // The original document is never mutated.
        ->and($document->content[0]['attrs']['version'])->toBe(1);
});

it('returns the very same document when nothing needs an upgrade', function (): void {
    $document = new MessageDocument(MessageDocument::SCHEMA_VERSION, [BadgeNode::node(2)]);

    [$upgraded, $failed, $attrs] = badgeVersioning()->upgradeDocument($document);

    expect($upgraded)->toBe($document)->and($failed)->toBe([])->and($attrs)->toBe([]);
});

it('touches only the requested slug and reports the slug of a failing upgrade', function (): void {
    $document = new MessageDocument(MessageDocument::SCHEMA_VERSION, [
        BadgeNode::node(1),
        ['type' => 'extension', 'attrs' => ['ext' => 'acme.broken', 'instanceId' => 'x', 'version' => 1, 'fallbackText' => '[broken]', 'data' => []]],
    ]);

    [$onlyBadge, $failedBadge] = badgeVersioning()->upgradeDocument($document, 'acme.badge');
    [, $failedAll] = badgeVersioning()->upgradeDocument($document);

    expect($onlyBadge->content[0]['attrs']['version'])->toBe(2)
        ->and($onlyBadge->content[1]['attrs']['version'])->toBe(1)
        ->and($failedBadge)->toBe([])
        ->and($failedAll)->toBe(['acme.broken']);
});
