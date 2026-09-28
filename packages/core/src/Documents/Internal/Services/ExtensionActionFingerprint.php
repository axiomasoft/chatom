<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Actors\ActorIdentity;
use Chatom\Actors\Contracts\Chatable;
use Chatom\Operations\Internal\Services\OperationFingerprint;

/**
 * Version 1 of the normalized extension.act intent (D19).
 *
 * Message, instance, type and schema version are also in the receipt target.
 * Action and value are fingerprint-only, so the same client key with a
 * different action or value conflicts. The client key is not in the digest.
 */
final readonly class ExtensionActionFingerprint
{
    public static function version1(
        string $panelId,
        Chatable $actor,
        string $messageId,
        string $instanceId,
        string $extension,
        int $version,
        string $actionId,
        mixed $value,
    ): OperationFingerprint {
        $identity = ActorIdentity::from($actor);

        return OperationFingerprint::version1([
            'action' => $actionId,
            'actor_id' => $identity->id,
            'actor_namespace' => $identity->namespace,
            'extension' => $extension,
            'instance_id' => $instanceId,
            'message_id' => $messageId,
            'panel_id' => $panelId,
            'value' => $value,
            'version' => $version,
        ]);
    }
}
