<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Populated;

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Module rows of the populated installation on top of PopulatedBaseline, the same in the default and the crm space
 * (same bigint ids): one message document per node version (chatom.poll, chatom.voice-message, chatom.image, all at
 * version 1) with its poll instance and its files, and a webhook endpoint whose signing secret is real ciphertext with
 * a pending delivery for the queued DeliverWebhook job. The values are the rows the send path wrote for these
 * documents, frozen: a rebuild inserts exactly the same bytes.
 */
final class PopulatedModules
{
    /** Plaintext of the signing secret of endpoint 2 (Standard Webhooks `whsec_` key). */
    public const string SECRET = 'whsec_cmVsb2NhdGlvbi1yZWhlYXJzYWwtc2VjcmV0LTAwMDE=';

    /** SECRET encrypted (Laravel `encrypted` cast) with the harness APP_KEY `base64:` of 32 × "a", AES-256-CBC. */
    public const string SECRET_CIPHERTEXT = 'eyJpdiI6IldZWFZNWTRZVXl1dVJGLzR1NzRHMUE9PSIsInZhbHVlIjoibmxEazYybHV6a0pJelZKanA1RkpVQ1NUQnp1d24vdGVqNWdWQWYwVSs1SGR0dWxQSW83UktBUXdDck1YWlFPeDU2KzdYSUJJVncycDV5c1drSmhQR1E9PSIsIm1hYyI6IjEyMWQyNTlkMmEwMWMyZDc4ZTUxNTcyMzBlYWRlMjQ3NjViOTAwY2UxMWMxNWYyYzFlYWFkOWUxZDg3ODlhYmQiLCJ0YWciOiIifQ==';

    public const int SECRET_VERSION = 3;

    public const int ENDPOINT = 2;

    public const int DELIVERY = 2;

    public const string ENDPOINT_URL = 'https://hooks.example.test/relocation';

    /** Message ids of the node documents in channel 1 of each bigint space. */
    public const array DOCUMENTS = ['chatom.poll' => 2, 'chatom.voice-message' => 3, 'chatom.image' => 4];

    private const string AT = '2026-10-01 12:00:00';

    public function populate(CompiledSchema $compiled): void
    {
        foreach (['default', PopulatedBaseline::CRM] as $space) {
            $this->populateSpace($compiled, $space);
        }
    }

    private function populateSpace(CompiledSchema $compiled, string $spaceId): void
    {
        $space = $compiled->space($spaceId) ?? throw new RuntimeException("No space [{$spaceId}].");
        $db = DB::connection(PopulatedBaseline::CONNECTION);
        $document = static fn (array $attrs): string => json_encode(
            ['schemaVersion' => 1, 'type' => 'doc', 'content' => [['type' => 'extension', 'attrs' => $attrs]]],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        $message = static fn (int $id, string $body, array $attrs): array => [
            'id' => $id, 'channel_id' => 1, 'position' => $id, 'position_source' => 'commit', 'revision' => 1,
            'sender_type' => 'user', 'sender_id' => '1', 'type' => 'regular', 'content' => $document($attrs), 'body' => $body,
            'status' => 'sent', 'silent' => false, 'extra_data' => 'null', 'created_at' => self::AT, 'updated_at' => self::AT,
        ];
        $poll = ['question' => 'Pick a fruit', 'options' => [['id' => 'A', 'label' => 'Apple'], ['id' => 'B', 'label' => 'Banana']], 'allowMultiselect' => false];
        $file = static fn (int $id, int $messageId, string $type, string $name, ?string $meta): array => [
            'id' => $id, 'message_id' => $messageId, 'channel_id' => 1, 'actor_type' => 'user', 'actor_id' => '1', 'type' => $type,
            'url' => "/storage/{$spaceId}/{$name}", 'size_bytes' => 64, 'name' => $name, 'meta' => $meta, 'state' => 'finalized',
            'storage_key' => "{$spaceId}/{$name}", 'storage_driver' => 'flysystem', 'created_at' => self::AT, 'updated_at' => self::AT,
        ];

        $rows = [
            'messages' => [
                $message(self::DOCUMENTS['chatom.poll'], '[poll] Pick a fruit', ['ext' => 'chatom.poll', 'instanceId' => 'poll-2', 'version' => 1, 'fallbackText' => '[poll] Pick a fruit', 'data' => $poll]),
                $message(self::DOCUMENTS['chatom.voice-message'], '[audio]', ['ext' => 'chatom.voice-message', 'instanceId' => 'audio-1', 'version' => 1, 'fallbackText' => '[audio]', 'data' => ['attachmentIndex' => 0]]),
                $message(self::DOCUMENTS['chatom.image'], '[image]', ['ext' => 'chatom.image', 'instanceId' => 'img-1', 'version' => 1, 'fallbackText' => '[image]', 'data' => ['attachmentIndex' => 0, 'alt' => 'a kitten']]),
            ],
            'polls' => [
                ['id' => 2, 'message_id' => self::DOCUMENTS['chatom.poll'], 'instance_id' => 'poll-2', 'version' => 1, 'data' => json_encode($poll, JSON_THROW_ON_ERROR), 'created_at' => self::AT, 'updated_at' => self::AT],
            ],
            'attachments' => [
                // The audio file metadata the media probe stored: duration and waveform.
                $file(2, self::DOCUMENTS['chatom.voice-message'], MediaKind::Voice->value, 'v.ogg', '{"duration_ms":18342,"waveform":[0,12,48,96,48,12,0]}'),
                $file(3, self::DOCUMENTS['chatom.image'], 'image', 'i.png', '{"width":2,"height":2}'),
            ],
            'webhook_endpoints' => [
                ['id' => self::ENDPOINT, 'url' => self::ENDPOINT_URL, 'events' => '["message.created"]', 'signing_secret' => self::SECRET_CIPHERTEXT, 'secret_version' => self::SECRET_VERSION, 'is_active' => true, 'revision' => 1, 'space' => $spaceId, 'delivery_scope' => 'storage', 'failure_count' => 0, 'created_at' => self::AT, 'updated_at' => self::AT],
            ],
            'webhook_deliveries' => [
                ['id' => self::DELIVERY, 'endpoint_id' => self::ENDPOINT, 'event_id' => 'evt-'.$spaceId.'-2', 'destination_revision' => self::ENDPOINT.':1', 'event' => 'message.created', 'payload' => '{"id":"evt-'.$spaceId.'-2","type":"message.created"}', 'status' => 'pending', 'attempts' => 0, 'next_retry_at' => self::AT, 'created_at' => self::AT, 'updated_at' => self::AT],
            ],
        ];

        foreach ($rows as $logical => $inserts) {
            $db->table($space->table($logical))->insert($inserts);
        }

        // The channel as the three sends left it.
        $db->table($space->table('channels'))->where('id', 1)->update(['next_message_position' => 4, 'last_message_id' => 4]);
    }
}
