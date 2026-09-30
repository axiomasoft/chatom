<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Space;

/**
 * Compiled spaces → schema spaces. Aliases are skipped (they write into their owner's tables; the compiler's collision
 * check still covers the owner). Called in the compile stage, never at request time.
 */
final class SchemaSpaces
{
    public const string DEFAULT_PREFIX = 'chatom';

    /**
     * @param  iterable<Space>  $spaces  frozen compiled spaces
     * @param  array<string, string>  $connectionPrefixes  connection name => config('database.connections.<name>.prefix') ?? ''
     * @return array{0: list<SchemaSpace>, 1: list<string>} [schema spaces, problems]
     */
    public static function from(iterable $spaces, array $connectionPrefixes): array
    {
        $result = [];
        $problems = [];

        foreach ($spaces as $space) {
            if ($space->aliasOfId() !== null) {
                continue;
            }

            $id = $space->getId();
            $isDefault = $id === 'default';
            $prefix = $space->tablePrefixValue() ?? ($isDefault ? self::DEFAULT_PREFIX : null);

            if ($prefix === null) {
                $problems[] = "space [{$id}]: a space with its own tables needs tablePrefix(); tables() only overrides single tables";

                continue;
            }

            $strategy = IdStrategy::tryFrom($space->idStrategyKey());

            if ($strategy === null) {
                $problems[] = "space [{$id}]: id strategy [{$space->idStrategyKey()}] is not one of uuid7, ulid, bigint";

                continue;
            }

            $connection = $space->connectionName();
            $result[] = new SchemaSpace(
                id: $id,
                isDefault: $isDefault,
                connection: $connection,
                connectionPrefix: $connectionPrefixes[$connection] ?? '',
                idStrategy: $strategy,
                tablePrefix: $prefix,
                tables: $space->tableOverrides(),
            );
        }

        return [$result, $problems];
    }
}
