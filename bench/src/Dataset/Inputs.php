<?php

declare(strict_types=1);

namespace Chatom\Bench\Dataset;

use Illuminate\Pagination\Cursor;
use RuntimeException;

/**
 * The ids the HTTP profiles need, computed from the layout (never read back from the database) and written next to the
 * seed manifest as `inputs-<tier>.json`; k6 loads it instead of re-implementing the id functions in JavaScript.
 */
final class Inputs
{
    /** @return array<string, mixed> */
    public static function build(Layout $layout): array
    {
        $tier = $layout->tier;
        $channels = [];
        $senders = [];

        for ($c = 0; $c < $tier->channels; $c++) {
            $channels[] = $layout->channelId($c);
            $senders[] = $layout->userId($layout->memberOf($c));
        }

        $users = static fn (int $count): array => array_map($layout->userId(...), range(0, $count - 1));
        $middle = intdiv($tier->hotMessages, 2);
        $spaceB = [];

        for ($c = 0; $c < $tier->spaceBChannels; $c++) {
            $spaceB[] = $layout->channelIdB($c);
        }

        return [
            'tier' => $tier->name,
            'seed' => $layout->seed,
            'actor' => $layout->actorId(),
            'channels' => $channels,
            'senders' => $senders,
            'actor_channels' => array_slice($channels, 2, min($tier->actorMemberships, $tier->channels) - 2),
            'hot_channel' => $layout->channelId(Names::HOT_CHANNEL),
            'roster_channel' => $layout->channelId(Names::ROSTER_CHANNEL),
            'hot_members' => $users($tier->hotMembers()),
            'storm_message' => $layout->stormMessageId(),
            'storm_users' => $users($tier->stormUsers),
            'emojis' => Names::EMOJIS,
            'poll_message' => $layout->pollMessageId(),
            'poll_instance' => Names::POLL_INSTANCE,
            'poll_options' => $tier->pollOptions,
            'poll_voters' => $users($tier->pollVotes),
            'readers' => array_map($layout->readerId(...), array_keys(Names::READERS)),
            // A raw Laravel cursor is accepted by the REST adapter: it points at the middle of the hot channel.
            'deep_cursor' => self::cursor($layout, $middle),
            'space_b' => ['channels' => $spaceB, 'members' => array_map($layout->userId(...), range(0, $tier->spaceBMembers() - 1))],
        ];
    }

    private static function cursor(Layout $layout, int $position): string
    {
        $cursor = new Cursor(['position' => $position, 'id' => $layout->messageId(Names::HOT_CHANNEL, $position)], true);

        return $cursor->encode();
    }

    public static function write(Layout $layout, string $directory): string
    {
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create [{$directory}].");
        }

        $path = rtrim($directory, '/').'/inputs-'.$layout->tier->name.'.json';
        file_put_contents($path, json_encode(self::build($layout), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $path;
    }
}
