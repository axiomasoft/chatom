<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Messages\Contracts;

use Packman\Attributes\Api;
use Chatom\Tests\Fixtures\Api\Errors\Exceptions\ChatomException;
use Chatom\Tests\Fixtures\Api\Messages\Data\MessageView;
use Chatom\Tests\Fixtures\Api\Messages\Data\SendMessage;

#[Api(since: '1.0')]
interface Messages
{
    /** @throws ChatomException */
    public function send(SendMessage $command): MessageView;

    /** @return list<MessageView> */
    public function history(string $channel): array;
}
