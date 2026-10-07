<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

/**
 * Reads the service limits out of `bench/compose.yaml` without a YAML parser (the bench app image has none): the file
 * keeps `cpus:` and `mem_limit:` as plain two-level keys under each service, which is all this needs.
 */
final class ComposeLimits
{
    /** @return array<string, array{cpus: int|float, mem: string}> */
    public static function read(?string $path = null): array
    {
        $path ??= dirname(__DIR__, 2).'/compose.yaml';

        if (! is_file($path)) {
            return [];
        }

        $limits = [];
        $service = null;
        $inServices = false;

        foreach ((($lines = file($path, FILE_IGNORE_NEW_LINES)) !== false ? $lines : []) as $line) {
            if (preg_match('/^services:\s*$/', $line) === 1) {
                $inServices = true;

                continue;
            }

            if ($inServices && preg_match('/^  ([a-z0-9_-]+):\s*$/', $line, $match) === 1) {
                $service = $match[1];

                continue;
            }

            if ($service !== null && preg_match('/^    cpus:\s*([0-9.]+)\s*$/', $line, $match) === 1) {
                $limits[$service]['cpus'] = str_contains($match[1], '.') ? (float) $match[1] : (int) $match[1];
            }

            if ($service !== null && preg_match('/^    mem_limit:\s*(\S+)\s*$/', $line, $match) === 1) {
                $limits[$service]['mem'] = $match[1];
            }
        }

        return array_filter($limits, static fn (array $limit): bool => isset($limit['cpus'], $limit['mem']));
    }
}
