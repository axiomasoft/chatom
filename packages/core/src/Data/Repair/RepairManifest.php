<?php

declare(strict_types=1);

namespace Chatom\Data\Repair;

use Chatom\Enums\Repair\RepairOutcome;
use Chatom\Enums\Telemetry\ProjectionCode;

/**
 * Write-free dry-run receipt. Bodies and row contents are never included.
 */
final readonly class RepairManifest
{
    public const string SCHEMA = 'chatom-repair-manifest/v1';

    /**
     * @param  list<string>  $ids
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public ProjectionCode $projection,
        public string $panelId,
        public array $ids,
        public int $count,
        public int $drifted,
        public string $digest,
        public RepairOutcome $outcome,
        public ?string $checkpoint = null,
        public ?string $reason = null,
        public array $extra = [],
    ) {}

    /**
     * @param  list<string>  $ids
     */
    public static function digestFor(string $panelId, ProjectionCode $projection, array $ids): string
    {
        $canonical = [$panelId, $projection->value, $ids];

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    public static function digestForScope(RepairScope $scope): string
    {
        return self::digestFor($scope->panelId, $scope->projection, $scope->canonicalIds());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'projection' => $this->projection->value,
            'panel' => $this->panelId,
            'count' => $this->count,
            'drifted' => $this->drifted,
            'digest' => $this->digest,
            'checkpoint' => $this->checkpoint,
            'outcome' => $this->outcome->value,
            'reason' => $this->reason,
            'ids' => $this->ids,
            'extra' => $this->extra,
        ];
    }
}
