<?php

declare(strict_types=1);

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Contracts\ProjectsPublicNode;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\NodeRegistry;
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
