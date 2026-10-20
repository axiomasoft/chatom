<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Schema;

use Acme\Board\BoardSpaceProvider;
use Acme\Board\Internal\Schema\Steps\V1_CreateBoardTopicThreads;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;

/**
 * What the board keeps about the threads of its topics. It is a component of its own, with a first step dated after the
 * first steps of the board and of the threads package: an installation that ran the board before the threads package
 * existed gets these tables as new steps, and the historical `acme_board` component stays as it was.
 */
final class BoardThreadsSchemaComponent implements SchemaComponent
{
    public function id(): string
    {
        return 'acme_board_threads';
    }

    public function tables(): array
    {
        return ['acme_board_topic_threads'];
    }

    public function steps(): array
    {
        return ['2026_10_23_000001_create_acme_board_topic_threads' => V1_CreateBoardTopicThreads::class];
    }

    public function dependsOn(): array
    {
        return ['core', 'acme_threads', 'acme_board'];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return $space->id === BoardSpaceProvider::SPACE && $space->feature('acme_threads');
    }
}
