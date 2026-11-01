<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Voice;

use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Nodes\Shape;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\SendMessage;
use Chatom\Spaces\Data\SpaceId;

/** Proposed trusted host export of ONE stabilized utterance, never a raw STT delta.
 * Host authenticates speaker and preserves session/utterance across reconnects.
 * Loqum completed segments require owner stabilization before this boundary.
 */
final readonly class FinalTranscript
{
    public const string KEY = 'agentools.final-transcript';

    public function __construct(public ?string $tenant, public SpaceId $space, public ChannelId $channel,
        public ActorRef $speaker, public string $session, public string $utterance, public string $text)
    {
        Shape::id($session);
        Shape::id($utterance);
    }

    public function command(): SendMessage
    {
        $key = 'stt:'.BridgeKeys::hash(['v' => 1, 'tenant' => BridgeKeys::tenant($this->tenant),
            'space' => $this->space->value, 'channel' => $this->channel->value, 'speaker' => (string) $this->speaker,
            'session' => $this->session, 'utterance' => $this->utterance]);

        return new SendMessage($this->channel, $this->speaker, MessageDocument::fromPlainText($this->text), $this->space, $key,
            contributions: [self::KEY => [$this]]);
    }
}
