<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Compatibility;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\ProjectsActionState;
use Chatom\Documents\Contracts\ProvidesViewerProjection;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Documents\Internal\Pipeline\ResolvedNode;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Packman\Attributes\Internal;

/** The only bridge invoking external-host model-valued action and replay contracts. */
#[Internal]
final readonly class LegacyHostExtensionAdapter
{
    public function __construct(private LegacyHostNodeStateAdapter $states) {}

    public function handler(NodeDefinition $definition): ExtensionHandler
    {
        $handler = resolve($definition->handler ?? throw new LogicException('Missing legacy host handler.'));

        if (! $handler instanceof ExtensionHandler) {
            throw new LogicException('Legacy host handler must implement its declared contract.');
        }

        return $handler;
    }

    /** @return class-string */
    public static function contract(): string
    {
        return ExtensionHandler::class;
    }

    public function handle(ResolvedNode $node, NodeActionInput $input): ExtensionActionResult
    {
        $this->states->guard($node->definition, SpaceId::from($input->space), 'LEGACY_HOST_EXTENSION_REQUIRED');
        $instance = $this->states->find($node->definition, SpaceId::from($input->space), $input->messageId, $input->instanceId, current: true)
            ?? throw ExtensionInstanceNotFoundException::forMessage('Extension instance has no current stored row.');
        $instance->setRelation('message', $node->message);

        if (! $node->handler instanceof ExtensionHandler) {
            throw new LogicException('Invalid legacy host handler.');
        }
        $response = $node->handler->handle($input->actionId, $input->value, $instance, $input->actor);
        $changed = $instance->wasChanged();
        $current = $this->states->find($node->definition, SpaceId::from($input->space), $input->messageId, $input->instanceId, current: true)
            ?? throw ExtensionInstanceNotFoundException::forMessage('Extension instance has no current stored row.');
        $data = $current->getAttribute('data');
        $actor = resolve(ActorDirectory::class)->refOf($input->actor);
        $viewer = $node->handler instanceof ProvidesViewerProjection
            ? $node->handler->projectForViewer($actor->id, [['actorType' => $actor->type, 'space' => $input->space,
                'messageId' => $input->messageId, 'instanceId' => $input->instanceId]]) : [];

        return new ExtensionActionResult($changed, $response, is_array($data) ? Values::record($data) : [], $viewer[$input->messageId][$input->instanceId] ?? null);
    }

    public function replayProjection(NodeDefinition $definition, SpaceId $space, object $handler, Message $message, Model $instance, Actor $actor): NodeActionProjection
    {
        $this->states->guard($definition, $space, 'LEGACY_HOST_EXTENSION_REQUIRED');

        if (! $handler instanceof ProjectsActionState) {
            throw ReceiptIntentException::forMessage('Committed extension receipt has no actor projection.');
        }
        $current = $this->states->find($definition, $space, Values::string($message->getKey()), Values::string($instance->getAttribute('instance_id')), current: true)
            ?? throw ExtensionInstanceNotFoundException::forMessage('Extension instance has no current stored row.');
        $current->setRelation('message', $message);
        $data = $current->getAttribute('data');

        return new NodeActionProjection($handler->projectAction($current, $actor), is_array($data) ? Values::record($data) : [], null);
    }
}
