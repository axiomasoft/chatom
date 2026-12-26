<?php

declare(strict_types=1);

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Contracts\ProjectsPublicNode;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\PublicDocumentProjection;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

final class PrivateReferenceCodec implements NodeCodec, ProjectsPublicNode
{
    public function decode(array $data): MessageNodePayload
    {
        throw new LogicException('This regression reads stored data only.');
    }

    public function encode(MessageNodePayload $payload): array
    {
        return $payload->toArray();
    }

    public function publicAttributes(array $attrs): array
    {
        return ['ext' => $attrs['ext'], 'instanceId' => $attrs['instanceId'], 'version' => 1,
            'fallbackText' => '[Reference]', 'data' => []];
    }
}

it('does not expose owner-only reference data in shared content nodes or derived body', function (): void {
    app()->instance(NodeRegistry::class, app(NodeRegistry::class)->with(NodeDefinition::make('private.reference')->codec(PrivateReferenceCodec::class)));
    $row = PortRows::message(PortRows::channel());
    $stored = new MessageDocument(1, [['type' => 'extension', 'attrs' => ['ext' => 'private.reference',
        'instanceId' => 'r1', 'version' => 1, 'data' => ['secret' => 'OWNER-ONLY'], 'fallbackText' => 'OWNER-ONLY']]]);
    $row->update(['content' => $stored->toArray(), 'body' => 'OWNER-ONLY']);
    $view = app(Messages::class)->find(new FindMessage(MessageId::from($row->getKey())));
    $wire = (new MessageResource($view))->toArray(Request::create('/'));

    expect(json_encode($wire))->not->toContain('OWNER-ONLY')
        ->and($view->body)->toBe('[Reference]')
        ->and($row->fresh()->content)->toBeSameJson($stored->toArray());
});

it('preserves PublicDocumentProjection invariants for plain docs, nested nodes, owner disclosure, and identity guards', function (): void {
    $registry = app(NodeRegistry::class)->with(NodeDefinition::make('private.reference')->codec(PrivateReferenceCodec::class));
    $projection = new PublicDocumentProjection($registry);

    // Plain document returns the exact same MessageDocument instance without copying.
    $plain = MessageDocument::fromPlainText('hello world');
    expect($projection->document($plain))->toBe($plain)
        ->and($projection->resolved([], $plain))->toBe([]);

    // Nested extension node inside paragraph is projected while preserving sibling text nodes.
    $nested = new MessageDocument(1, [[
        'type' => 'paragraph',
        'content' => [
            ['type' => 'text', 'text' => 'Before '],
            ['type' => 'extension', 'attrs' => [
                'ext' => 'private.reference',
                'instanceId' => 'r-nested',
                'version' => 1,
                'data' => ['secret' => 'HIDDEN'],
                'fallbackText' => 'HIDDEN',
            ]],
            ['type' => 'text', 'text' => ' after'],
        ],
    ]]);
    $projectedNested = $projection->document($nested);
    expect($projectedNested)->not->toBe($nested)
        ->and(json_encode($projectedNested->toArray()))->not->toContain('HIDDEN')
        ->and($projectedNested->content[0]['content'][0])->toBe(['type' => 'text', 'text' => 'Before '])
        ->and($projectedNested->content[0]['content'][1]['attrs']['fallbackText'])->toBe('[Reference]')
        ->and($projectedNested->content[0]['content'][2])->toBe(['type' => 'text', 'text' => ' after']);

    // Unknown/disabled node with disclosure: owner still redacts private data on egress.
    $ownerOnly = new MessageDocument(1, [[
        'type' => 'paragraph',
        'content' => [[
            'type' => 'extension',
            'attrs' => [
                'ext' => 'retired.plugin',
                'instanceId' => 'r-owner',
                'version' => 2,
                'disclosure' => 'owner',
                'data' => ['secret' => 'STILL-HIDDEN'],
                'fallbackText' => 'STILL-HIDDEN',
            ],
        ]],
    ]]);
    $projectedOwner = $projection->document($ownerOnly);
    expect(json_encode($projectedOwner->toArray()))->not->toContain('STILL-HIDDEN')
        ->and($projectedOwner->content[0]['content'][0]['attrs']['fallbackText'])->toBe('[Reference]')
        ->and($projectedOwner->content[0]['content'][0]['attrs']['version'])->toBe(2);

    // Tampered identity in codec still throws PUBLIC_NODE_IDENTITY_CHANGED.
    $tamperingCodec = new class implements NodeCodec, ProjectsPublicNode
    {
        public function decode(array $data): MessageNodePayload
        {
            throw new LogicException('unused');
        }

        public function encode(MessageNodePayload $payload): array
        {
            return $payload->toArray();
        }

        public function publicAttributes(array $attrs): array
        {
            return ['ext' => 'other.ext', 'instanceId' => 'tampered', 'version' => 1, 'fallbackText' => '', 'data' => []];
        }
    };
    $tamperProjection = new PublicDocumentProjection(
        app(NodeRegistry::class)->with(NodeDefinition::make('tamper.node')->codec($tamperingCodec::class)),
    );
    $tamperDoc = new MessageDocument(1, [[
        'type' => 'paragraph',
        'content' => [[
            'type' => 'extension',
            'attrs' => ['ext' => 'tamper.node', 'instanceId' => 't1', 'version' => 1, 'data' => []],
        ]],
    ]]);
    expect(fn (): MessageDocument => $tamperProjection->document($tamperDoc))
        ->toThrow(LogicException::class, 'PUBLIC_NODE_IDENTITY_CHANGED');

    // ImmutableJson UTF-8 validation with mb_check_encoding rejects invalid keys and strings.
    expect(fn (): mixed => ImmutableJson::copy("\x80\x81"))
        ->toThrow(InvalidArgumentException::class, 'valid UTF-8')
        ->and(fn (): array => ImmutableJson::object(["\xFF" => 'ok']))
        ->toThrow(InvalidArgumentException::class, 'valid UTF-8');
});
