<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Messages\Models\Message;

/** Source probe: a feature saves a foreign-bound model; the sink is checked at the table, not the folder. Never executed. */
final class ForeignModelSave
{
    public function viaCoreModel(Message $message): void
    {
        $message->setAttribute('body', 'x');
        $message->save();
    }

    public function viaHostBoundSubclass(): void
    {
        $post = new ForumMessage;
        $post->forceFill(['body' => 'y'])->saveQuietly();
        ForumMessage::query()->where('id', 1)->update(['body' => 'z']);
    }

    public function viaStatic(): void
    {
        Message::create(['body' => 'x']);
    }
}
