<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Services;

use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Validation\ValidationException;

/**
 * Rejects a taxonomy parent that is the node itself or that closes a cycle.
 * Database checks catch the self-row; this walk catches a longer loop.
 */
final class ForumTaxonomyGraph
{
    public function assertParent(string $table, ?string $id, ?string $parentId): void
    {
        if ($parentId === null || $parentId === '') {
            return;
        }

        if ($id !== null && $id !== '' && $parentId === $id) {
            throw ValidationException::withMessages([
                'parent_id' => ['A taxonomy node cannot parent itself.'],
            ]);
        }

        $seen = [];

        if ($id !== null && $id !== '') {
            $seen[$id] = true;
        }

        $current = $parentId;

        while ($current !== null && $current !== '') {
            if (isset($seen[$current])) {
                throw ValidationException::withMessages([
                    'parent_id' => ['A taxonomy parent would close a cycle.'],
                ]);
            }

            $seen[$current] = true;
            $next = resolve(SpaceTransactions::class)->connection(SpaceId::from((resolve(ForumCompanionContext::class)->space())->getId()))
                ->table($table)->where('id', $current)->value('parent_id');
            $current = $next === null ? null : StoredValue::string($next);
        }
    }
}
