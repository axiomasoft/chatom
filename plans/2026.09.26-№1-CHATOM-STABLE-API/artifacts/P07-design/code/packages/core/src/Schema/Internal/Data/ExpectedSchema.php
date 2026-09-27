<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Data;

/**
 * The schema the recorded steps would produce, keyed by database table name (connection prefix included).
 * Column types are Blueprint types ('uuid', 'string', 'unsignedBigInteger' …); TypeMap maps them per driver.
 *
 * @phpstan-type Table array{
 *     columns: array<string, array{type: string, nullable: bool}>,
 *     primary: list<string>,
 *     indexes: array<string, array{columns: list<string>, unique: bool}>,
 *     foreign: array<string, array{columns: list<string>, on: string, references: list<string>, on_delete: string}>,
 *     objects: array<string, string>
 * }
 */
final class ExpectedSchema
{
    /** @var array<string, Table> */
    public array $tables = [];

    /** @return list<string> */
    public function tableNames(): array
    {
        $names = array_keys($this->tables);
        sort($names);

        return $names;
    }
}
