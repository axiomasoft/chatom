<?php

declare(strict_types=1);

namespace Chatom\Http\Controllers;

use Chatom\Http\Resources\CursorResourceCollection;
use Chatom\Http\Resources\MentionResource;
use Chatom\Services\Mentions\MentionService;
use Illuminate\Http\Request;

/**
 * Thin HTTP entry for the mentions-inbox (F2): the acting Chatable's own
 * mentions, cursor-paginated, through MentionService and out via MentionResource.
 * No Eloquent calls here. Authorization is implicit: the inbox is scoped to the
 * actor (user_id = the actor), so there is no extra grant beyond the chatom.user
 * middleware having resolved the actor (it 401s otherwise).
 */
final class MentionController extends Controller
{
    public function __construct(
        private readonly MentionService $mentions,
    ) {}

    /**
     * Cursor-paginated mentions of the acting Chatable, newest first (read).
     */
    public function index(Request $request): CursorResourceCollection
    {
        $mentions = $this->mentions->forActor(
            actor: $this->actor($request),
            cursor: $this->cursor($request, $this->listScope($request, 'mentions', (string) $this->actor($request)->getChatomId())),
            limit: $this->paginationLimit($request),
            panel: $this->panel($request),
        );

        return MentionResource::collection($mentions);
    }
}
