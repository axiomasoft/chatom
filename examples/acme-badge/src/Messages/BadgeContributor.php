<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Messages;

use Chatom\Messages\Contracts\MessageViewContributor;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\DatabaseManager;

/**
 * Adds `acme_badges` (the awarded titles) to message views, one query per page. Badges arrive as content nodes, so
 * the send payload has no badge field: `acme_badges` is prohibited on send and never stands in for content.
 */
final readonly class BadgeContributor implements MessageViewContributor
{
    public const string FIELD = 'acme_badges';

    public function __construct(private DatabaseManager $database, private SpaceDefinitions $spaces) {}

    public function key(): string
    {
        return self::FIELD;
    }

    public function sendRules(): array
    {
        return [self::FIELD => ['prohibited']];
    }

    public function contentKey(): string
    {
        return self::FIELD;
    }

    public function fromValidated(array $input): array
    {
        return [];
    }

    public function hydrate(SpaceId $chatSpace, array $page): array
    {
        if ($page === []) {
            return [];
        }

        $space = $this->spaces->get($chatSpace);
        $ids = array_map(static fn ($message): string => $message->id->value, $page);
        $fields = [];

        foreach ($this->database->connection($space->connectionName())->table($space->table('badge_award_projection'))
            ->whereIn('message_id', $ids)->orderBy('instance_id')->get(['message_id', 'title']) as $row) {
            $fields[(string) $row->message_id][self::FIELD][] = (string) $row->title;
        }

        return $fields;
    }
}
