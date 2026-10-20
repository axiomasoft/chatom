<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Pipeline;

use Acme\Board\BoardPlugin;
use Acme\Board\Data\CreateTopic;
use Acme\Board\Data\TopicOpened;
use Acme\Board\Internal\Settings\BoardSettings;
use Acme\Threads\Contracts\ThreadSubjects;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;

/**
 * Opens a topic in the transaction of the operation: the channel, the board's row, and, once the board discusses its
 * topics through the threads package, the subject binding with the board's row that points at it.
 */
final readonly class PersistCreateTopic implements Stage
{
    public function __construct(
        private Channels $channels,
        private SpaceDefinitions $spaces,
        private SpaceTransactions $transactions,
        private BoardSettings $settings,
        private ThreadSubjects $subjects,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof CreateTopic);

        $space = $context->space();
        $channel = $this->channels->create(new CreateChannel(
            type: BoardPlugin::TYPE,
            createdBy: $context->actor(),
            space: $space,
            name: $command->title,
            title: $command->title,
        ));
        $channelId = $channel->id->value;
        $definition = $this->spaces->get($space);
        $connection = $this->transactions->connection($space);

        $connection->table($definition->table('acme_board_topics'))->insert(['channel_id' => $channelId, 'title' => $command->title]);

        if ($this->settings->threads) {
            $this->subjects->bind($space, $channelId, BoardPlugin::TYPE, $command->reference);
            $connection->table($definition->table('acme_board_topic_threads'))->insert(['channel_id' => $channelId, 'opened_at' => now()]);
        }
        $context->put(new TopicOpened($channelId));
    }
}
