<?php

declare(strict_types=1);

namespace Acme\Board;

use Acme\Board\Internal\Models\BoardChannel;
use Acme\Board\Internal\Models\BoardMember;
use Acme\Board\Internal\Models\BoardMention;
use Acme\Board\Internal\Models\BoardMessage;
use Acme\Board\Internal\Models\BoardReaction;
use Acme\Board\Internal\Settings\BoardSettings;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The board's own space: its channels, members and messages live in board_* tables, so the board stays apart from the
 * default messenger. From the release that discusses topics through the threads package the space also switches the
 * `acme_threads` capability on, which is what makes the threads tables exist here.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
final class BoardSpaceProvider extends ChatSpaceProvider
{
    public const string SPACE = 'board';

    public function space(Space $space): Space
    {
        $settings = $this->settings()->get(BoardSettings::class);

        return $space
            ->id(self::SPACE)
            ->channelType(BoardPlugin::TYPE)
            ->idStrategy($settings->idStrategy)
            ->tablePrefix(self::SPACE)
            ->models([
                'channel' => BoardChannel::class,
                'member' => BoardMember::class,
                'message' => BoardMessage::class,
                'reaction' => BoardReaction::class,
                'mention' => BoardMention::class,
            ])
            ->features([
                'reactions' => true,
                'threads' => true,
                'pins' => false,
                'attachments' => false,
                ...($settings->threads ? ['acme_threads' => true] : []),
            ]);
    }
}
