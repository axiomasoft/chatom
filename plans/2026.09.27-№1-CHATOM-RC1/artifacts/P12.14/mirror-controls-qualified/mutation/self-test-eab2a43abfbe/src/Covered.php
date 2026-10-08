<?php
declare(strict_types=1);
namespace ChatomMutationFixture;
final class Covered {
public static function next(int $value): int {
return $value + 1;
}
}
