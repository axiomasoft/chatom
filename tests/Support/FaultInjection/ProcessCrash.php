<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\FaultInjection;

use Chatom\Tests\Support\Concurrency\ActorOutcome;
use Chatom\Tests\Support\Concurrency\ProcessWorker;

/**
 * Crash is an observed OS process boundary (SIGKILL), not a catchable fake exception.
 */
final class ProcessCrash
{
    public static function kill(ProcessWorker $worker): ActorOutcome
    {
        $backendPid = $worker->backendPid();
        $osPid = $worker->osPid();
        $worker->kill();

        return new ActorOutcome(
            actor: $worker->actor,
            status: 'crashed',
            backendPid: $backendPid,
            osPid: $osPid,
            sqlstate: null,
            message: 'SIGKILL at observed worker boundary',
        );
    }
}
