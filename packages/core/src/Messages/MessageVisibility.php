<?php

declare(strict_types=1);

namespace Chatom\Messages;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as OwnerVisibility;
use Chatom\Messages\Models\Message;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** @deprecated 1.0 ViewerMessageReader and MessageListingScope. Host-only compatibility; unreleased announcement, no removal scheduled. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class MessageVisibility
{
    private function __construct(public bool $includesWithheld) {}

    public static function stream(): self
    {
        return new self(includesWithheld: false);
    }

    public static function forViewer(Actor $viewer, Channel $channel): self
    {
        return new self(includesWithheld: OwnerVisibility::forViewer($viewer, $channel)->includesWithheld);
    }

    public static function decided(bool $moderator): self
    {
        return new self(includesWithheld: $moderator);
    }

    /** @param Builder<covariant \Illuminate\Database\Eloquent\Model>|QueryBuilder $query */
    public function constrain(Builder|QueryBuilder $query, ?string $table = null): void
    {
        OwnerVisibility::decided($this->includesWithheld)->constrain($query, $table);
    }

    public function shows(Message $message): bool
    {
        return OwnerVisibility::decided($this->includesWithheld)->shows($message);
    }
}
