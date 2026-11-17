<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal;

use Chatom\Audit\Audits;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Configuration\Internal\Settings\OperationRecorders;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/** Keeps the configured synchronous host recorder ABI out of required audit producers. */
#[Internal]
final class LegacyHostAuditAdapter
{
    /** @return class-string<AuditRecorder> */
    public static function contract(): string
    {
        return AuditRecorder::class;
    }

    public static function register(Container $container): void
    {
        $container->singleton(static function (Container $app): AuditRecorder {
            $class = Values::makeAs($app, OperationRecorders::class, OperationRecorders::class)->auditRecorder;

            return Values::makeAs($app, $class, AuditRecorder::class);
        });
        $container->singleton(Audits::class);
    }

    /** A legacy recorder is usable for required work only when it also implements the idempotent contract. */
    public static function sink(Container $container): ?IdempotentAuditSink
    {
        $recorder = Values::makeAs($container, AuditRecorder::class, AuditRecorder::class);

        return $recorder instanceof IdempotentAuditSink ? $recorder : null;
    }
}
