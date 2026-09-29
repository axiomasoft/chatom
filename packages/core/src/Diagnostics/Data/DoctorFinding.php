<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Data;

use Chatom\Attributes\Spi;

/**
 * One doctor finding (D25 E-DOCTOR). Severity is closed: error|warning|info.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class DoctorFinding
{
    public function __construct(
        public string $code,
        public string $severity,
        public string $slice,
        public string $message,
        public string $remediation = '',
    ) {}

    /**
     * @return array{code: string, severity: string, slice: string, message: string, remediation: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'severity' => $this->severity,
            'slice' => $this->slice,
            'message' => $this->message,
            'remediation' => $this->remediation,
        ];
    }

    public static function fromCapability(CapabilityDiagnostic $diagnostic): self
    {
        return new self(
            code: $diagnostic->code,
            severity: $diagnostic->severity,
            slice: 'DOC-CONFIG',
            message: $diagnostic->message,
            remediation: $diagnostic->remediation,
        );
    }
}
