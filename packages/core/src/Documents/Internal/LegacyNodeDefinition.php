<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Enums\NodeKind;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\Exceptions\InvalidExtensionDefinitionException;
use Chatom\Documents\NodeDefinition;
use Illuminate\Database\Eloquent\Model;

/**
 * Translates the array of the removed `chatom.nodes` config block into a NodeDefinition for companions that still
 * register through the legacy registration bridge (its extension() method).
 *
 * @internal Temporary seam; removed with LegacyRegistration in PLAN3.P08.5.
 */
final class LegacyNodeDefinition
{
    /**
     * @param  array<string, mixed>  $definition  keys: version, payload, interactive, storage (a NodeStorage value), reference_policy, handler, node_kind, model
     * @return array{0: NodeDefinition, 1: class-string<MessageNodePayload>|null} the definition and its payload class
     *
     * @throws InvalidExtensionDefinitionException
     */
    public static function fromArray(string $slug, array $definition): array
    {
        $handler = self::classOrNull($definition['handler'] ?? null);

        if (($definition['interactive'] ?? false) === true && $handler === null) {
            throw InvalidExtensionDefinitionException::forMessage("An interactive extension [{$slug}] requires a handler class-string.");
        }
        $storage = NodeStorage::tryFrom((string) ($definition['storage'] ?? 'inline'))
            ?? throw InvalidExtensionDefinitionException::forMessage("An extension [{$slug}] storage must be a NodeStorage value.");
        $reference = ReferencePolicy::tryFrom((string) ($definition['reference_policy'] ?? 'snapshot'))
            ?? throw InvalidExtensionDefinitionException::forMessage("An extension [{$slug}] reference_policy must be one of: snapshot, reference, both.");
        $kind = NodeKind::tryFrom((string) ($definition['node_kind'] ?? 'block'))
            ?? throw InvalidExtensionDefinitionException::forMessage("An extension [{$slug}] node_kind must be one of: block, inline.");
        /** @var class-string<Model>|null $model */
        $model = self::classOrNull($definition['model'] ?? null);
        $version = $definition['version'] ?? 1;
        /** @var class-string<MessageNodePayload>|null $payload */
        $payload = self::classOrNull($definition['payload'] ?? null);

        return [
            new NodeDefinition(
                slug: $slug,
                version: is_int($version) ? $version : 1,
                kind: $kind,
                storage: $storage,
                reference: $reference,
                handler: $handler,
                stateModel: $model,
            ),
            $payload,
        ];
    }

    private static function classOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
