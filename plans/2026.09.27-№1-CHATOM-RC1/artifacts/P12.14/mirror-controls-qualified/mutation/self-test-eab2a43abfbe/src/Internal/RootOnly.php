<?php
declare(strict_types=1);
namespace ChatomMutationFixture;
final class RootOnly {
public static function next(int $value): int {
return $value + 2;
}
}
