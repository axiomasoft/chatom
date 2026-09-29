<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Legacy\Internal;

use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Plugins\Legacy\DoctorSliceContributor;
use Chatom\Spaces\Space;
use Illuminate\Contracts\Config\Repository;

/** @internal Temporary seam; replaced by the plugin registrar. */
final readonly class WebhookWorkerDoctorSlice implements DoctorSliceContributor
{
    public function __construct(private Repository $config) {}

    public function sliceCode(): string
    {
        return 'DOC-WORKER';
    }

    public function slice(Space $space): array
    {
        $timeout = (int) $this->config->get('chatom-webhooks.timeout', 10);
        $lease = (int) $this->config->get('chatom-webhooks.lease_seconds', 40);
        $findings = [];

        if ($timeout < 1 || $lease <= $timeout) {
            $findings[] = new DoctorFinding(
                code: 'DOC-WORKER-001',
                severity: 'error',
                slice: 'DOC-WORKER',
                message: 'Webhook lease_seconds does not outlive timeout.',
                remediation: 'Set chatom-webhooks.lease_seconds greater than chatom-webhooks.timeout.',
            );
        }

        return [$findings, ['timeout' => $timeout, 'lease_seconds' => $lease]];
    }
}
