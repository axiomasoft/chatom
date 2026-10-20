<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Schema;

use Acme\Threads\Internal\Schema\Steps\V1_CreateThreadNodes;
use Acme\Threads\Internal\Schema\Steps\V1_CreateThreadSubjects;
use Acme\Threads\ThreadsPlugin;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;

/** The threads tables exist in the spaces whose owner switched the `acme_threads` capability on, and nowhere else. */
final class ThreadsSchemaComponent implements SchemaComponent
{
    public function id(): string
    {
        return 'acme_threads';
    }

    public function tables(): array
    {
        return ['acme_thread_subjects', 'acme_thread_nodes'];
    }

    public function steps(): array
    {
        return [
            '2026_10_21_000001_create_acme_thread_subjects' => V1_CreateThreadSubjects::class,
            '2026_10_21_000002_create_acme_thread_nodes' => V1_CreateThreadNodes::class,
        ];
    }

    public function dependsOn(): array
    {
        return ['core'];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return $space->feature(ThreadsPlugin::CAPABILITY);
    }
}
