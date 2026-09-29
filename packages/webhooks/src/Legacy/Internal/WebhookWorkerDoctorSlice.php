<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Legacy\Internal;

use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Plugins\Legacy\DoctorSliceContributor;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;

/** @internal Temporary seam; replaced by the plugin registrar. */
final readonly class WebhookWorkerDoctorSlice implements DoctorSliceContributor
{
    public function __construct(private WebhookDeliveryPolicy $policy) {}

    public function sliceCode(): string
    {
        return 'DOC-WORKER';
    }

    public function slice(Space $space): array
    {
        $timeout = $this->policy->timeout;
        $lease = $this->policy->leaseSeconds;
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
