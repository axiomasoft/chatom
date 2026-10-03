<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Spaces;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

/** A space provider that records what ChatSpaceProvider::validate() receives and can refuse the set. */
final class ValidatingSpace extends ChatSpaceProvider
{
    /** @var list<list<string>> the sorted space ids of each validate() call */
    public static array $calls = [];

    public static ?string $refuseWhenSeen = null;

    public static function reset(): void
    {
        self::$calls = [];
        self::$refuseWhenSeen = null;
    }

    public function space(Space $space): Space
    {
        return $space->id('validating')->tablePrefix('chatom_validating');
    }

    public function validate(array $spaces): void
    {
        $ids = array_keys($spaces);
        sort($ids);
        self::$calls[] = $ids;

        if (self::$refuseWhenSeen !== null && isset($spaces[self::$refuseWhenSeen])) {
            throw InvalidConfigurationException::forMessage('Space [validating] refuses a set with ['.self::$refuseWhenSeen.'].');
        }
    }
}
