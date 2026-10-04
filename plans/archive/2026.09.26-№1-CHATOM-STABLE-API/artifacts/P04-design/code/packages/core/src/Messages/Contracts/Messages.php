<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Attributes\Api;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Support\Data\Page;

/**
 * Messages module of the Application API. Applications call it; they never implement it
 * (a new method is MINOR). Implementation: Chatom\Messages\Internal\Services\MessagesApi.
 */
#[Api(since: '1.0')]
interface Messages
{
    /** @throws \Chatom\Errors\Exceptions\ChatomException */
    public function send(SendMessage $command): SendMessageResult;

    /** @throws \Chatom\Errors\Exceptions\ChatomException */
    public function edit(EditMessage $command): MessageView;

    /** @throws \Chatom\Errors\Exceptions\ChatomException */
    public function delete(DeleteMessage $command): void;

    /** @throws \Chatom\Errors\Exceptions\ChatomException */
    public function find(FindMessage $query): MessageView;

    /**
     * @return Page<MessageView>
     *
     * @throws \Chatom\Errors\Exceptions\ChatomException
     */
    public function history(MessageHistory $query): Page;
}
