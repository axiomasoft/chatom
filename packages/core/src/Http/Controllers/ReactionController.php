<?php

declare(strict_types=1);

namespace Chatom\Http\Controllers;

use Chatom\Chatom;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Exceptions\Messages\MessageNotFoundException;
use Chatom\Http\Requests\AddReactionRequest;
use Chatom\Http\Resources\ReactionResource;
use Chatom\Models\Messages\Message;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for reactions: add/remove through ReactionService (which owns
 * the membership + flag + grant rule via SenderAuthorization), message lookups
 * through the read repository, responses through ReactionResource. No Eloquent
 * calls and no re-implemented authorization here.
 */
final class ReactionController extends Controller
{
    public function __construct(
        private readonly Chatom $chatom,
        private readonly MessageRepository $messages,
    ) {}

    /**
     * Add an emoji reaction to a message (write). The reaction rule is enforced by
     * the service (ReactionNotAllowedException -> 403/422 mapping).
     */
    public function store(AddReactionRequest $request, string $message): JsonResponse
    {
        $model = $this->resolveMessage($request, $message);

        $reaction = $this->chatom->reactions()->add(
            message: $model,
            actor: $this->actor($request),
            emoji: $request->emoji(),
        );

        return ReactionResource::make($reaction)
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Remove an emoji reaction from a message (write, idempotent).
     */
    public function destroy(AddReactionRequest $request, string $message): Response
    {
        $model = $this->resolveMessage($request, $message);

        $this->chatom->reactions()->remove(
            message: $model,
            actor: $this->actor($request),
            emoji: $request->emoji(),
        );

        return response()->noContent();
    }

    private function resolveMessage(Request $request, string $id): Message
    {
        $message = $this->messages->find(id: $id, panel: $this->panel($request));

        if (! $message instanceof Message) {
            throw new MessageNotFoundException("Unknown chatom message [{$id}].");
        }

        return $message;
    }
}
