<?php

declare(strict_types=1);

namespace AgenTools\Chatom;

use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Nodes\ReferenceV1ToV2;
use AgenTools\Chatom\Nodes\Shape;
use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\ProvidesViewerProjection;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Data\SpaceId;

/** Uses the existing batched viewer projection seam. References never execute an action. */
final readonly class TranscriptProjector implements ExtensionHandler, ProvidesViewerProjection
{
    public function __construct(private MessageSnapshotReader $messages, private SourceAccess $sources) {}

    public function handle(NodeActionContext $context): ExtensionActionResult
    {
        throw new NodePayloadException('reference_is_not_executable');
    }

    public function projectAction(NodeActionReadContext $context): NodeActionProjection
    {
        return new NodeActionProjection([], [], null);
    }

    public function projectForViewer(string $viewerId, array $instances): array
    {
        $groups = $result = [];
        foreach ($instances as $instance) {
            $groups[$instance['space']][$instance['actorType']][] = $instance;
        }
        foreach ($groups as $spaceName => $types) {
            $space = SpaceId::from((string) $spaceName);
            foreach ($types as $type => $pairs) {
                $viewer = ActorRef::of($type, $viewerId);
                $wanted = array_fill_keys(array_map(static fn (array $p): string => $p['messageId']."\0".$p['instanceId'], $pairs), true);
                $ids = array_values(array_unique(array_column($pairs, 'messageId')));
                foreach (array_chunk($ids, 200) as $chunk) {
                    $messageIds = array_map(MessageId::from(...), $chunk);
                    $rows = $this->messages->findMany($space, $messageIds);
                    $outer = array_map(static fn (MessageSnapshot $row): SourceReference => SourceReference::fromArray([
                        'owner' => 'chatom', 'id' => $row->id->value, 'channel_id' => $row->channel->value]), $rows);
                    $outerGrants = $this->sources->visible($space, $viewer, $outer);
                    $candidates = $refs = [];
                    foreach ($rows as $index => $row) {
                        $outerKey = $outer[$index]->key();

                        if (! ($outerGrants[$outerKey] ?? false)) {
                            continue;
                        }
                        foreach ($row->content->extensionNodes() as $attrs) {
                            $slug = $attrs['ext'] ?? null;
                            $instance = $attrs['instanceId'] ?? null;

                            if (! is_string($slug) || ! is_string($instance) || ! isset($wanted[$row->id->value."\0".$instance])) {
                                continue;
                            }
                            $codecClass = TranscriptPlugin::CODECS[$slug] ?? null;

                            $versions = match ($slug) {
                                'agentools.response' => [1],
                                'agentools.ai-citation' => [1, 2, 3],
                                default => [1, 2],
                            };

                            if ($codecClass === null || ! in_array($attrs['version'] ?? null, $versions, true)) {
                                continue;
                            }

                            try {
                                $atom = Shape::atom($attrs);
                                $data = $atom['data'];

                                if ($slug !== 'agentools.response' && $atom['version'] === 1) {
                                    $data = (new ReferenceV1ToV2)->upgrade($data);
                                }
                                $data = (new $codecClass)->decode($data)->toArray();
                                $response = $slug === 'agentools.response' ? ResponseIdentity::fromArray($data) : null;
                                $reference = $response instanceof ResponseIdentity ? $response->supersedes : SourceReference::fromArray(Shape::record($data['source']));
                            } catch (NodePayloadException) {
                                continue; // Malformed/future content stays opaque in storage and private on egress.
                            }

                            if ($reference instanceof SourceReference) {
                                $refs[$reference->key()] = $reference;
                            }
                            $candidates[] = [$outer[$index], $instance, $response, $reference, $row->revision,
                                $data['source_revision'] ?? null, $outerKey];
                        }
                    }
                    if ($candidates === []) {
                        continue;
                    }
                    $references = array_values($refs);
                    if ($references === []) {
                        $grants = [];
                        $externalVersions = [];
                        $current = [];
                        foreach ($rows as $row) {
                            $current[$row->id->value] = $row;
                        }
                        $currentGrants = $outerGrants;
                    } else {
                        $grants = $this->sources->visible($space, $viewer, $references);
                        $externalVersions = $this->sources->externalRevisions($space, $viewer, $references);
                        // Owner IO may race a local hide/edit/revoke. Never project the pre-call snapshot afterward.
                        $current = [];
                        foreach ($this->messages->findMany($space, $messageIds) as $row) {
                            $current[$row->id->value] = $row;
                        }
                        $currentGrants = $this->sources->visible($space, $viewer, $outer);
                    }
                    $pinned = [];
                    foreach ($candidates as [, , , $reference, , $sourceRevision]) {
                        if ($sourceRevision !== null && $reference instanceof SourceReference && $reference->owner === 'chatom') {
                            $pinned[$reference->id] = MessageId::from($reference->id);
                        }
                    }
                    $sourceRows = [];
                    foreach (array_chunk(array_values($pinned), 200) as $batch) {
                        foreach ($this->messages->findMany($space, $batch) as $sourceRow) {
                            $sourceRows[$sourceRow->id->value] = $sourceRow;
                        }
                    }
                    // Raw source rows only attest an already authorized exact version after the last owner IO.
                    foreach ($candidates as [$outerRef, $instance, $response, $reference, $revision, $sourceRevision, $outerKey]) {
                        $message = $outerRef->id;
                        $row = $current[$message] ?? null;

                        if ($row === null || $row->revision !== $revision || $row->channel->value !== $outerRef->channel
                            || ! ($currentGrants[$outerKey] ?? false)) {
                            continue;
                        }

                        $sourceRow = $reference instanceof SourceReference ? ($sourceRows[$reference->id] ?? null) : null;

                        if ($reference instanceof SourceReference && (! ($grants[$reference->key()] ?? false)
                            || $sourceRevision !== null && ($reference->owner !== 'chatom'
                                ? ($externalVersions[$reference->key()] ?? null) !== $sourceRevision
                                : ($sourceRow === null || $sourceRow->revision !== $sourceRevision
                                    || $sourceRow->channel->value !== $reference->channel || $sourceRow->type !== MessageType::Regular
                                    || $sourceRow->status->isHiddenFromStream())))) {
                            $result[$message][$instance] = ['redacted' => true];

                            continue;
                        }
                        $result[$message][$instance] = $response instanceof ResponseIdentity
                            ? ['response_version' => $response->version, 'state' => $response->state, 'supersedes' => $response->supersedes?->toArray()]
                            : ['source' => $reference?->toArray(), ...($sourceRevision === null ? [] : ['source_revision' => $sourceRevision])];
                    }
                }
            }
        }

        return $result;
    }
}
