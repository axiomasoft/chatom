<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Implementers;

use Acme\ChatomBadge\Tests\Implementers\Models\TwoChannel;
use Acme\ChatomBadge\Tests\Implementers\Models\TwoMember;
use Acme\ChatomBadge\Tests\Implementers\Models\TwoMention;
use Acme\ChatomBadge\Tests\Implementers\Models\TwoMessage;
use Acme\ChatomBadge\Tests\Implementers\Models\TwoPin;
use Acme\ChatomBadge\Tests\Implementers\Models\TwoReaction;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

/** A second space of the host, as `chatom:make-space acme_two --prefix=acme_two_chat` scaffolds it. */
final class AcmeSpace extends ChatSpaceProvider
{
    public const string ID = 'acme_two';

    public function space(Space $space): Space
    {
        return $space
            ->id(self::ID)
            ->tablePrefix('acme_two_chat')
            ->idStrategy('uuid7')
            ->models([
                'channel' => TwoChannel::class,
                'member' => TwoMember::class,
                'message' => TwoMessage::class,
                'reaction' => TwoReaction::class,
                'pin' => TwoPin::class,
                'mention' => TwoMention::class,
            ]);
    }
}
