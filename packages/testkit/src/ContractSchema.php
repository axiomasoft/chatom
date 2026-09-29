<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\Http\Internal\Contract\ContractFiles;
use Opis\JsonSchema\Validator;
use RuntimeException;

final class ContractSchema
{
    public static function assert(string $schemaName, mixed $payload): void
    {
        self::assertFile(ContractFiles::schema($schemaName), $payload);
    }

    public static function assertFile(string $path, mixed $payload): void
    {
        $validator = new Validator;
        $schema = json_decode((string) file_get_contents($path), false);
        $data = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), false);
        $result = $validator->validate($data, $schema);

        if ($result->isValid()) {
            return;
        }

        throw new RuntimeException(basename($path).': '.(string) json_encode($result->error(), JSON_PRETTY_PRINT));
    }
}
