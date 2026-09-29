<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Chatom\Messages\Contracts\MessagePipe;

final readonly class PipelineSettings
{
    /**
     * @param  list<class-string<MessagePipe>>  $sendMessage
     */
    public function __construct(
        public array $sendMessage,
    ) {}

}
