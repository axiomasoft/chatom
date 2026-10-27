<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Audit;

use Chatom\Audit\Data\AuditSinkDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

final class AuditSinkPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('test.audit');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->auditSink(new AuditSinkDefinition('test.audit', FaultAuditSink::class, 1));
        $registrar->auditSink(new AuditSinkDefinition('test.audit.other', FaultAuditSink::class, 1));
    }
}
