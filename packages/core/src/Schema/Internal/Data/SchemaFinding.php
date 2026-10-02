<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Data;

/** One difference between the expected and the actual schema of a space. */
final readonly class SchemaFinding
{
    public const array KINDS = [
        'column-definition-unverified', 'index-definition-unverified', 'column-auto-increment', 'column-collation', 'column-generation', 'object-definition-unverified', 'object-definition', 'foreign-key-definition-unverified',
        'missing-table', 'unexpected-table', 'missing-column', 'unexpected-column', 'column-type', 'column-nullable',
        'primary-key', 'missing-index', 'index-shape', 'unexpected-index', 'missing-foreign-key', 'foreign-key-shape',
        'unexpected-foreign-key', 'missing-object', 'unexpected-object', 'space-drift',
    ];

    public function __construct(
        public string $table,
        public string $kind,
        public string $subject,
        public string $expected = '',
        public string $actual = '',
    ) {}

    public function line(): string
    {
        $detail = $this->expected === '' && $this->actual === '' ? '' : " expected [{$this->expected}] actual [{$this->actual}]";

        return "{$this->kind} {$this->table}.{$this->subject}{$detail}";
    }
}
