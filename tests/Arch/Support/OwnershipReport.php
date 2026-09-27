<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

/** @phpstan-import-type Violation from OwnershipRegistry */
final readonly class OwnershipReport
{
    /**
     * @param  list<Violation>  $new
     * @param  list<Violation>  $stale
     * @param  list<Violation>  $overlaps
     * @param  list<array{kind:string, at:string}>  $unresolved
     */
    public function __construct(
        public array $new,
        public array $stale,
        public array $overlaps,
        public int $unresolvedDelta,
        public array $unresolved,
    ) {}

    public function isGreen(): bool
    {
        return $this->new === [] && $this->stale === [] && $this->overlaps === [] && $this->unresolvedDelta === 0;
    }

    public function diagnostics(): string
    {
        $lines = [];
        foreach (['new', 'stale', 'overlaps'] as $category) {
            foreach ($this->{$category} as $row) {
                $lines[] = $category.': '.$row['kind'].' '.$row['object'].' found_in='.$row['found_in'].' declared_by='.$row['declared_by'];
            }
        }
        $lines[] = 'unresolvedDelta='.$this->unresolvedDelta;
        foreach ($this->unresolved as $row) {
            $lines[] = 'unresolved: '.$row['kind'].' '.$row['at'];
        }

        return implode("\n", $lines);
    }
}
