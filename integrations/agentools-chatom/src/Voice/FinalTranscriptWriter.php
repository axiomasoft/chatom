<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Voice;

use AgenTools\Chatom\Bridge\BridgeScope;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessageResult;

/** Uses the existing canonical commit, strict receipt and single incoming relay. No interim API/store. */
final readonly class FinalTranscriptWriter
{
    public function __construct(private Messages $messages, private BridgeScope $scope) {}

    public function write(FinalTranscript $final): SendMessageResult
    {
        $this->scope->assert($final->tenant, $final->space, $final->space);

        return $this->messages->send($final->command());
    }
}
