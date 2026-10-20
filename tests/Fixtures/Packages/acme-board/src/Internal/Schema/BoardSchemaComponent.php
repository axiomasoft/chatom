<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Schema;

use Acme\Board\BoardSpaceProvider;
use Acme\Board\Internal\Schema\Steps\V1_CreateBoardTopics;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;

/** The board tables exist in the board space only. */
final class BoardSchemaComponent implements SchemaComponent
{
    public function id(): string
    {
        return 'acme_board';
    }

    public function tables(): array
    {
        return ['acme_board_topics'];
    }

    public function steps(): array
    {
        return ['2026_10_22_000001_create_acme_board_topics' => V1_CreateBoardTopics::class];
    }

    public function dependsOn(): array
    {
        return ['core'];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return $space->id === BoardSpaceProvider::SPACE;
    }
}
