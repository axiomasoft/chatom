<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Errors\Exceptions\InvalidCommandException;

/**
 * The actor a `mention` node names. The canonical attrs are `actorType` and `actorId`. A node stored before them names
 * its target by `userId` alone, which is read as an actor of the historical type `user` (never of the type a host
 * configures today) unless the node carries an explicit `actorType`. The stored document is not rewritten: every reader
 * (the validator, the plain-text renderer, the structured mention extractor) resolves the target through here.
 */
final class MentionTarget
{
    /**
     * The mentioned actor, or null when the node does not name one usable: no id, an id that is not 1..64 bytes, an
     * `actorId` without its `actorType`, or an `actorId` and a legacy `userId` that disagree.
     *
     * @param  array<string, mixed>  $attrs
     */
    public static function of(array $attrs): ?ActorRef
    {
        $id = self::id($attrs);

        if ($id === null) {
            return null;
        }
        $type = $attrs['actorType'] ?? (array_key_exists('actorId', $attrs) ? null : ActorRef::USER);

        if (! is_string($type)) {
            return null;
        }

        try {
            return ActorRef::of($type, $id);
        } catch (InvalidCommandException) {
            return null;
        }
    }

    /**
     * Whether the node names an id at all (canonical `actorId` or legacy `userId`), however unusable the target is.
     *
     * @param  array<string, mixed>  $attrs
     */
    public static function names(array $attrs): bool
    {
        return self::scalar($attrs['actorId'] ?? null) !== null || self::scalar($attrs['userId'] ?? null) !== null;
    }

    /**
     * The id a node names: the canonical `actorId`, else the legacy `userId`; null when none or when both are given
     * and differ.
     *
     * @param  array<string, mixed>  $attrs
     */
    private static function id(array $attrs): ?string
    {
        $actorId = self::scalar($attrs['actorId'] ?? null);
        $userId = self::scalar($attrs['userId'] ?? null);

        if ($actorId !== null && $userId !== null && $actorId !== $userId) {
            return null;
        }

        return $actorId ?? $userId;
    }

    private static function scalar(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }
}
