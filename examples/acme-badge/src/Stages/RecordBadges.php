<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Stages;

use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Illuminate\Database\DatabaseManager;

final readonly class RecordBadges implements Stage
{
    public function __construct(private SpaceDefinitions $spaces, private DatabaseManager $database) {}

    public function handle(OperationContext $context): void
    {
        $space = $this->spaces->get($context->space());
        $message = $context->get(SentMessage::class)->message;
        foreach ($context->get(ValidatedBadges::class)->titles as $instance => $title) {
            $this->database->connection($context->connection())->table($space->table('badge_awards'))->insert([
                'message_id' => $message->getKey(), 'instance_id' => $instance,
                'title' => $title, 'awarded_at' => $message->getAttribute('created_at'),
            ]);
        }
    }
}
