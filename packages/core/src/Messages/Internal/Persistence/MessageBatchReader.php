<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Persistence;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Space;
use Chatom\Spaces\SpaceTransaction;

final class MessageBatchReader
{
    /** @param list<string> $ids
     * @return list<Message>
     */
    public function findMany(array $ids, Space $space): array
    {
        if ($ids === []) {
            return [];
        }
        $class = $space->model('message');
        /** @var Message $model */
        $model = new $class;
        SpaceTransaction::assertSame(space: $space, model: $model);

        return $model->newQuery()->where('space', $space->getId())->whereKey($ids)->get()->all();
    }
}
