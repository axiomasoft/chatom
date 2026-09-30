<?php

declare(strict_types=1);

namespace Chatom\Schema\Exceptions;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;

/**
 * Schema components and spaces cannot be compiled together. Thrown at boot (or chatom:optimize) with every problem
 * at once, never during a request or a migration.
 */
#[Api(since: '1.0')]
final class InvalidSchemaException extends ChatomException
{
    /** @var list<string> */
    private array $problems = [];

    /** @param  non-empty-list<string>  $problems */
    public static function fromProblems(array $problems): self
    {
        $problems = array_values(array_unique($problems));
        sort($problems);
        $exception = new self(
            ErrorCode::InvalidSchema->value,
            ErrorCode::InvalidSchema->category(),
            "Invalid chatom schema:\n - ".implode("\n - ", $problems),
            ['problems' => count($problems)],
        );
        $exception->problems = $problems;

        return $exception;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }
}
