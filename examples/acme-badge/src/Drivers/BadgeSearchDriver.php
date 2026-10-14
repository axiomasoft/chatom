<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Drivers;

use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Illuminate\Database\DatabaseManager;

/**
 * Finds the messages of one channel by badge title. It answers with ids only; core reads and authorizes the rows.
 * The cursor is the last message id of the previous page.
 */
final readonly class BadgeSearchDriver implements SearchDriver
{
    public function __construct(private SpaceDefinitions $spaces, private DatabaseManager $database) {}

    public function search(SearchQuery $request): SearchResult
    {
        $space = $this->spaces->get($request->space);
        $awards = $space->table('badge_awards');
        $messages = $space->table('messages');
        $ids = $this->database->connection($space->connectionName())->table($awards)
            ->join($messages, $messages.'.id', '=', $awards.'.message_id')
            ->where($messages.'.channel_id', $request->channelId)
            ->where($awards.'.title', 'like', '%'.addcslashes($request->text, '%_\\').'%')
            ->when($request->cursor !== null, static fn ($query) => $query->where($awards.'.message_id', '>', $request->cursor))
            ->orderBy($awards.'.message_id')->distinct()->limit($request->limit + 1)
            ->pluck($awards.'.message_id')->map(static fn (mixed $id): string => (string) $id)->all();
        $page = array_slice($ids, 0, $request->limit);

        return new SearchResult($page, count($ids) > $request->limit ? $page[array_key_last($page)] : null);
    }
}
