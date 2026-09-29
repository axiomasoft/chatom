<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

final readonly class OperationRecorders
{
    public function __construct(
        public string $signalRecorder,
        public string $auditRecorder,
    ) {}

}
