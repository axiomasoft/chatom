<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

/**
 * Read-only doctor report. Never mutates state.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DoctorReport
{
    /**
     * @param  list<DoctorFinding>  $findings
     * @param  array<string, array<string, mixed>>  $slices
     */
    public function __construct(
        public bool $ok,
        public array $findings,
        public array $slices,
        public string $space,
        public string $generatedAt,
    ) {}

    /**
     * @return array{ok: bool, space: string, generated_at: string, findings: list<array<string, string>>, slices: array<string, array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'space' => $this->space,
            'generated_at' => $this->generatedAt,
            'findings' => array_map(
                static fn (DoctorFinding $finding): array => $finding->toArray(),
                $this->findings,
            ),
            'slices' => $this->slices,
        ];
    }
}
