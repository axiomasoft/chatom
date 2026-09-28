<?php

declare(strict_types=1);

namespace Chatom\Http\Controllers;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\ScopeResolver;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;

/**
 * Thin base for the chatom HTTP access layer. It owns only the cross-cutting
 * plumbing every controller needs: pulling the ResolveChatomUser-stashed actor
 * out of the request attribute, resolving route-bound channels/messages through
 * the space-aware services (never Eloquent directly), and turning a failed policy
 * check into a domain exception (NotAMemberException for membership/view denials,
 * ActionNotAllowedException for grant denials — both 403, distinct error codes).
 * No business logic.
 */
abstract class Controller extends BaseController
{
    /**
     * The acting Actor resolved by the ResolveChatomUser middleware. Protected
     * routes are guaranteed to have it (the middleware 401s otherwise).
     */
    protected function actor(Request $request): Actor
    {
        /** @var Actor $actor */
        $actor = $request->attributes->get(ResolveChatomUser::ATTRIBUTE);

        return $actor;
    }

    /**
     * The optional space selector carried on the request (query/body). Omitted
     * input names the default space; an unknown or non-string id fails closed
     * before lookup.
     */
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

        app(ScopeResolver::class)->requireSpace($space);

        return $space;
    }

    /**
     * Turn a policy boolean into a 403 when it denies. Keeps the controllers a
     * single readable line; the access decision lives in the policy. The exception
     * type picks the machine-readable error code: membership/view denials default to
     * NotAMemberException (not_a_member), grant denials pass ActionNotAllowedException
     * (action_not_allowed) — both 403.
     *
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
