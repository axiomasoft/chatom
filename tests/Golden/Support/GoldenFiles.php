<?php

declare(strict_types=1);

namespace Chatom\Tests\Golden\Support;

use RuntimeException;

final class GoldenFiles
{
    public static function directory(): string
    {
        return getenv('CHATOM_GOLDEN_DIR') ?: dirname(__DIR__);
    }

    public static function manifest(): array
    {
        return json_decode(file_get_contents(self::directory().'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function assert(string $relative, mixed $payload): void
    {
        $file = self::directory().'/'.$relative;
        $rules = array_values(array_filter(self::manifest()['unordered_paths'], fn (array $rule): bool => $rule['file'] === $relative));
        $actual = GoldenNormalizer::json($payload, $rules);

        if (getenv('CHATOM_GOLDEN_UPDATE') === '1') {
            if (getenv('CI') !== false) {
                throw new RuntimeException('Golden writing is forbidden in CI');
            }
            file_put_contents($file, $actual);
        }

        if (! is_file($file)) {
            throw new RuntimeException('Missing golden: '.$relative);
        }
        expect($actual)->toBe(file_get_contents($file), $relative);
    }
}
