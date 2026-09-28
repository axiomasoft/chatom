<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Data;

/**
 * Read-only doctor report. Never mutates state.
 */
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
        public string $panel,
        public string $generatedAt,
    ) {}

    /**
     * @return array{ok: bool, panel: string, generated_at: string, findings: list<array<string, string>>, slices: array<string, array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'panel' => $this->panel,
            'generated_at' => $this->generatedAt,
            'findings' => array_map(
                static fn (DoctorFinding $finding): array => $finding->toArray(),
                $this->findings,
            ),
            'slices' => $this->slices,
        ];
    }
}
