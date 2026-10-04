<?php
declare(strict_types=1);
namespace Chatom\Tests\Fixtures\Api\Forum\Topics\Internal;
use Chatom\Tests\Fixtures\Api\Messages\Data\SendMessage;
use Chatom\Tests\Fixtures\Api\Messages\Data\Unmarked;
use Chatom\Tests\Fixtures\Api\Messages\Internal\Services\MessageService;
final class Uses
{
    /** @param \Chatom\Tests\Fixtures\Api\Messages\Internal\Services\MessageService $s */
    public function go(MessageService $s, SendMessage $m, Unmarked $u): void {}
}
