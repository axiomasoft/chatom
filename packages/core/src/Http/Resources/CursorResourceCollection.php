<?php

declare(strict_types=1);

namespace Chatom\Http\Resources;

use Chatom\Http\Internal\Contract\HistoryCursor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class CursorResourceCollection extends AnonymousResourceCollection
{
    /**
     * @param  array<string, mixed>  $default
     * @return array<string, mixed>
     */
    public function paginationInformation(mixed $request, mixed $paginated, array $default): array
    {
        $scope = $request instanceof Request
            ? $request->attributes->get('chatom_cursor_scope')
            : null;

        if (! is_string($scope) || $scope === '') {
            return $default;
        }

        $meta = is_array($default['meta'] ?? null) ? $default['meta'] : [];
        $nextRaw = $meta['next_cursor'] ?? null;
        $prevRaw = $meta['prev_cursor'] ?? null;
        $next = is_string($nextRaw) ? HistoryCursor::wrap($scope, $nextRaw) : null;
        $prev = is_string($prevRaw) ? HistoryCursor::wrap($scope, $prevRaw) : null;

        return [
            'links' => $default['links'] ?? [],
            'meta' => array_merge($meta, [
                'cursor' => $next,
                'next_cursor' => $next,
                'prev_cursor' => $prev,
            ]),
        ];
    }
}
