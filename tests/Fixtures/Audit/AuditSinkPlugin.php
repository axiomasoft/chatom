<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Audit;

use Chatom\Audit\Data\AuditSinkDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

final class AuditSinkPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('test.audit');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->auditSink(new AuditSinkDefinition('test.audit', FaultAuditSink::class, 1));
        $registrar->auditSink(new AuditSinkDefinition('test.audit.other', FaultAuditSink::class, 1));
    }
}
