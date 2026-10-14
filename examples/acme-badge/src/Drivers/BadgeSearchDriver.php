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
        $connection = $this->database->connection($space->connectionName());
        // An explicit ESCAPE: SQLite and PostgreSQL have no default one (and `\\` is a syntax error on MySQL); LOWER()
        // makes the match case-insensitive on PostgreSQL too.
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $request->text).'%';
        $title = $connection->getQueryGrammar()->wrap($awards.'.title');
        $ids = $connection->table($awards)
            ->join($messages, $messages.'.id', '=', $awards.'.message_id')
            ->where($messages.'.channel_id', $request->channelId)
            ->whereRaw("LOWER({$title}) LIKE LOWER(?) ESCAPE '!'", [$pattern])
            ->when($request->cursor !== null, static fn ($query) => $query->where($awards.'.message_id', '>', $request->cursor))
            ->orderBy($awards.'.message_id')->distinct()->limit($request->limit + 1)
            ->pluck($awards.'.message_id')->map(static fn (mixed $id): string => (string) $id)->all();
        $page = array_slice($ids, 0, $request->limit);

        return new SearchResult($page, count($ids) > $request->limit ? $page[array_key_last($page)] : null);
    }
}
