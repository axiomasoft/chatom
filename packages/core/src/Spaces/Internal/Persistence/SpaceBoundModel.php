<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Persistence;

use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/** A fresh model of the class the space registry binds to a logical entity. */
#[Internal]
final class SpaceBoundModel
{
    public static function make(SpaceRegistry $spaces, SpaceTransactions $transactions, ?string $space, string $entity): Model
    {
        $resolved = $spaces->get($space ?? 'default');

        /** @var class-string<Model> $class */
        $class = $resolved->model($entity);
        $model = new $class;
        $transactions->assertSame(space: $resolved->spaceId(), model: $model);
        $entityKey = $spaces->entityTableKey($class);

        // The class table is the default space. A prefixed space keeps its own physical name.
        if ($entityKey !== null) {
            $model->setTable($resolved->table($entityKey));
        }

        return $model;
    }
}
