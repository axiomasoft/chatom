<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Chatom\Audit\Internal\LegacyHostAuditAdapter;
use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Settings\OperationRecorders;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Internal\NullSignalRecorder;

final class OperationsSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.operations';
    }

    public function settingsClass(): string
    {
        return OperationRecorders::class;
    }

    public function compile(ConfigReader $config): OperationRecorders
    {
        return new OperationRecorders($config->className('signal_recorder', NullSignalRecorder::class, SignalRecorder::class, doc: 'SignalRecorder class for operation telemetry; null keeps the built-in no-op recorder.'), $config->className('audit_recorder', DatabaseAuditRecorder::class, LegacyHostAuditAdapter::contract(), doc: 'AuditRecorder class; null keeps the built-in database recorder.'));
    }
}
