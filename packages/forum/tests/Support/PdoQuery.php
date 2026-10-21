<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use PDO;
use PDOStatement;
use RuntimeException;

final class PdoQuery
{
    public static function run(PDO $pdo, string $sql): PDOStatement
    {
        $statement = $pdo->query($sql);

        if ($statement === false) {
            throw new RuntimeException('Test database query failed.');
        }

        return $statement;
    }
}
