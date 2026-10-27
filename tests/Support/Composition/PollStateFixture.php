<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Composition;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Contracts\Documents;
use Chatom\Documents\Data\ActOnNode;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Tests\Fixtures\Composition\PortRows;

final class PollStateFixture
{
    public const string A = '11111111-1111-4111-8111-111111111111';

    public const string B = '22222222-2222-4222-8222-222222222222';

    public static function document(bool $multiple = true, string $instance = 'same'): MessageDocument
    {
        return MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'extension', 'attrs' => [
            'ext' => 'chatom.poll', 'instanceId' => $instance, 'version' => 1, 'fallbackText' => 'Poll',
            'data' => ['question' => 'Fruit?', 'options' => [['id' => 'A', 'label' => 'Apple'], ['id' => 'B', 'label' => 'Banana']], 'allowMultiselect' => $multiple],
        ]]]]);
    }

    public static function message(bool $multiple = true): MessageView
    {
        $channel = PortRows::channel();
        PortRows::seat($channel, self::A);
        PortRows::seat($channel, self::B);

        return app(Messages::class)->send(new SendMessage(ChannelId::from($channel->getKey()), self::actor(), self::document($multiple)))->message;
    }

    public static function actor(string $id = self::A): ActorRef
    {
        return ActorRef::of('user', $id);
    }

    public static function act(MessageView $message, mixed $value, string $key, string $actor = self::A, string $action = 'vote'): mixed
    {
        return app(Documents::class)->act(new ActOnNode($message->id, 'same', $action, $value, self::actor($actor), $key));
    }
}
