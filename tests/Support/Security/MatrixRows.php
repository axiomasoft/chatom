<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Security;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Illuminate\Support\Facades\Route;

final class MatrixRows
{
    public static function all(): array
    {
        return require dirname(__DIR__, 2).'/Integration/Security/authorization-matrix.php';
    }

    public static function expected(array $row, string $entry, string $role): string
    {
        $value = $row['expect'][$role];

        return is_array($value) ? $value[$entry] : $value;
    }

    /** @param bool|null $uploads true: only attachment uploads, false: everything else, null: all */
    public static function expand(?bool $uploads = null): array
    {
        $cases = [];
        foreach (self::all() as $row) {
            if ($uploads !== null && MatrixPolicyCheck::isUpload($row) !== $uploads) {
                continue;
            }
            foreach ($row['entries'] as $entry) {
                foreach ($row['expect'] as $role => $expected) {
                    foreach ($entry === 'http' ? $row['routes'] : [null] as $route) {
                        $name = implode(' × ', array_filter([$row['op'], $row['scenario'] ?? null, $entry, $route, $role]));
                        $cases[$name] = [$row, $entry, $role, self::expected($row, $entry, $role), $route];
                    }
                }
            }
        }

        return $cases;
    }

    /**
     * Every `$of`-th case starting at `$index`, keys kept: a long matrix is split over several test files so parallel
     * workers share it. The shards of one matrix are exactly its cases, each once.
     *
     * @param  array<string, mixed>  $cases
     * @return array<string, mixed>
     */
    public static function shard(array $cases, int $index, int $of): array
    {
        $shard = [];
        $position = 0;

        foreach ($cases as $name => $case) {
            if ($position++ % $of === $index) {
                $shard[$name] = $case;
            }
        }

        return $shard;
    }

    public static function coverageErrors(array $rows): array
    {
        $operations = array_keys(app(RuntimeDefinitions::class)->pipelines->pipelines);
        $covered = array_column(array_filter($rows, static fn ($row) => ! isset($row['kind'])), 'op');
        $errors = [];
        foreach (array_diff($operations, $covered) as $op) {
            $errors[] = 'missing operation: '.$op;
        }
        foreach (array_diff($covered, $operations) as $op) {
            $errors[] = 'unknown operation: '.$op;
        }
        $knownExtras = ['attachments.upload', 'typing.start', 'typing.stop', 'presence.online', 'channels.search', 'messages.show', 'presence.heartbeat', 'realtime.channel', 'worker.scope', 'worker.agent', 'webhooks.assign-egress-profile'];
        $coveredRoutes = [];
        foreach ($rows as $row) {
            if (isset($row['kind']) && ! in_array($row['op'], $knownExtras, true)) {
                $errors[] = 'unknown extra: '.$row['op'];
            }

            if (array_keys($row['expect']) !== ['outsider', 'guest', 'member', 'muted', 'removed', 'moderator', 'owner', 'other_space']) {
                $errors[] = 'incomplete roles: '.$row['op'];
            }

            if ($row['why'] === '') {
                $errors[] = 'missing policy: '.$row['op'];
            }
            foreach ($row['routes'] as $route) {
                if (! in_array('http', $row['entries'], true)) {
                    $errors[] = 'route lacks HTTP driver: '.$route;
                }
                $coveredRoutes[] = 'chatom.'.$route;

                if (Route::getRoutes()->getByName('chatom.'.$route) === null) {
                    $errors[] = 'unknown route: '.$route;
                }
            }
        }
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'chatom.') && array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) !== [] && ! in_array($route->getName(), $coveredRoutes, true)) {
                $errors[] = 'missing mutation route: '.$route->getName();
            }
        }

        return $errors;
    }
}
