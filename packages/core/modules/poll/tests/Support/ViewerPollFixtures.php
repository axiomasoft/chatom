<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Models\Message;
use Chatom\Poll\PollServiceProvider;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__, 4).'/tests/Support/ViewerProjectionFixtures.php';

/**
 * Send a message carrying a single chatom.poll node and return it.
 *
 * @param  array<int, array{id: string, label: string}>  $options
 */
function vpPollMessage(
    Channel $channel,
    Actor $sender,
    string $instanceId = 'poll-1',
    bool $allowMultiselect = false,
    array $options = [
        ['id' => 'A', 'label' => 'Apple'],
        ['id' => 'B', 'label' => 'Banana'],
    ],
    ?string $space = null,
): Message {
    return vpSend($channel, $sender, MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [[
            'type' => 'extension',
            'attrs' => [
                'ext' => PollServiceProvider::SLUG,
                'instanceId' => $instanceId,
                'version' => 1,
                'fallbackText' => '[poll]',
                'data' => [
                    'question' => 'Pick',
                    'options' => $options,
                    'allowMultiselect' => $allowMultiselect,
                ],
            ],
        ]],
    ]), $space);
}

/**
 * Cast a vote for the actor on the poll instance via the real action
 * endpoint (the only write path; viewer_state must then surface on READ).
 *
 * @param  string|array<int, string>  $value
 * @return TestResponse<Response>
 */
function vpVote(Message $message, string $instanceId, string|array $value, string $actor, string $key, ?string $space = null): TestResponse
{
    $payload = ['action_id' => 'vote', 'value' => $value, 'idempotency_key' => $key];

    if ($space !== null) {
        $payload['space'] = $space;
    }

    return vpRequest('postJson', [
        route('chatom.nodes.actions', ['message' => $message->getKey(), 'instance' => $instanceId]),
        $payload,
        ['X-Chatom-Actor' => $actor],
    ]);
}
