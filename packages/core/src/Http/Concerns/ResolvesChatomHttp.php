<?php

declare(strict_types=1);

namespace Chatom\Http\Concerns;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Attributes\Spi;
use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Support\Internal\Values;
use Illuminate\Http\Request;

/**
 * Request plumbing shared by HTTP controllers: the authenticated actor, the
 * optional space selector, cursor pagination and the visibility gate. Access decisions stay in the
 * policies; this trait only turns a boolean into the matching domain exception.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
trait ResolvesChatomHttp
{
    protected function actor(Request $request): Actor
    {
        /** @var Actor $actor */
        $actor = $request->attributes->get(ResolveChatomUser::ATTRIBUTE);

        return $actor;
    }

    protected function space(Request $request): ?string
    {
        if (! $request->exists('space')) {
            return null;
        }

        $space = $request->input('space');

        if (! is_string($space)) {
            throw UnknownSpaceException::forMessage('Unknown chatom space.');
        }

        if ($space === '') {
            return null;
        }

        resolve(ScopeResolver::class)->requireSpace($space);

        return $space;
    }

    /**
     * @param  class-string<NotAMemberException|ActionNotAllowedException>  $exception
     *
     * @throws ChatomException
     */
    protected function authorizeOrFail(
        bool $allowed,
        string $message = 'This action is unauthorized.',
        string $exception = NotAMemberException::class,
    ): void {
        if (! $allowed) {
            throw $exception::forMessage($message);
        }
    }

    /**
     * Visibility before ability: a channel the actor may not view answers exactly like a missing one (the same 404
     * and body), so neither an id, a space selector nor a status code tells that a private channel exists. Ability
     * checks on a visible channel stay 403. Every channel-addressed endpoint resolves its channel through here.
     *
     * @throws ChannelNotFoundException
     */
    protected function visibleChannelOrFail(Request $request, ?Channel $channel, string $id): Channel
    {
        if (! $channel instanceof Channel || ! $this->mayView($request, $channel)) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }

    /**
     * A message is visible when its channel is; otherwise it answers exactly like a missing message (404, same body,
     * keyed by the requested id — never the id of its channel).
     *
     * @throws MessageNotFoundException
     */
    protected function visibleMessageOrFail(Request $request, ?Message $message, string $id): Message
    {
        $channel = $message instanceof Message
            ? resolve(ChannelLookup::class)->find(id: Values::string($message->channel_id), space: $this->space($request))
            : null;

        if (! $message instanceof Message || ! $channel instanceof Channel || ! $this->mayView($request, $channel)) {
            throw MessageNotFoundException::forMessage("Unknown chatom message [{$id}].");
        }

        return $message;
    }

    /**
     * The visibility gate for a resource addressed by its own key (a forum topic slug, a flag id) that lives in
     * $channel: $missing is the exception the endpoint throws when that key does not exist.
     *
     * @throws ChatomException
     */
    protected function visibleOrFail(Request $request, Channel $channel, ChatomException $missing): Channel
    {
        if (! $this->mayView($request, $channel)) {
            throw $missing;
        }

        return $channel;
    }

    /** The one visibility decision of the HTTP layer: the channel policy of the channel's space. */
    protected function mayView(Request $request, Channel $channel): bool
    {
        return resolve(ChannelPolicies::class)->forChannel($channel)->view($this->actor($request), $channel);
    }

    protected function paginationLimit(Request $request): ?int
    {
        return PaginationQuery::limit($request);
    }

    protected function cursor(Request $request, string $scope): ?string
    {
        PaginationQuery::bindScope($request, $scope);

        return PaginationQuery::cursor($request, $scope);
    }

    protected function listScope(Request $request, string $feed, string $subject): string
    {
        return $feed.':'.($this->space($request) ?? 'default').':'.$subject;
    }
}
