<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Stages;

use Chatom\Messages\Pipeline\PersistedMessage;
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
        $message = $context->get(PersistedMessage::class)->message;
        foreach ($context->get(ValidatedBadges::class)->titles as $instance => $title) {
            $this->database->connection($context->connection())->table($space->table('badge_awards'))->insert([
                'message_id' => $message->id->value, 'instance_id' => $instance,
                'title' => $title, 'awarded_at' => $message->createdAt->format('Y-m-d H:i:s'),
            ]);
            $this->database->connection($context->connection())->table($space->table('badge_award_projection'))->insert([
                'message_id' => $message->id->value, 'instance_id' => $instance, 'title' => $title,
            ]);
        }
    }
}
