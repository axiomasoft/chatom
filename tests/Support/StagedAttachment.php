<?php

declare(strict_types=1);

namespace Chatom\Tests\Support;

use Chatom\Attachments\Models\Attachment;
use Chatom\Contracts\Chatable;
use Chatom\Data\Attachments\AttachmentData;
use Chatom\Enums\Attachments\MediaState;
use Chatom\Models\Channels\Channel;
use Chatom\Operations\ActorIdentity;
use Chatom\Panels\PanelRegistry;

/** Test fixture for send semantics; no bytes are written by this fixture. */
final class StagedAttachment
{
    public static function forSend(AttachmentData $data, Chatable $sender, Channel $channel, ?string $panel = null): AttachmentData
    {
        $resolved = app(PanelRegistry::class)->get($panel ?? 'default');
        /** @var class-string<Attachment> $class */
        $class = $resolved->model('attachment');
        $identity = ActorIdentity::from($sender);

        $row = $class::query()->create([
            'message_id' => null,
            'channel_id' => (string) $channel->getKey(),
            'actor_namespace' => $identity->namespace,
            'actor_id' => $identity->id,
            'state' => MediaState::Validated,
            'storage_key' => $data->url,
            'url' => 'staging',
            'type' => $data->type,
            'size_bytes' => $data->sizeBytes,
            'name' => $data->name,
            'meta' => $data->meta === [] ? null : $data->meta,
        ]);
        $row->url = (string) $row->getKey();
        $row->save();

        return new AttachmentData(
            type: $data->type,
            url: (string) $row->getKey(),
            sizeBytes: $data->sizeBytes,
            name: $data->name,
            meta: $data->meta,
        );
    }
}
