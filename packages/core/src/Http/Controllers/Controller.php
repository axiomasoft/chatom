<?php

declare(strict_types=1);

namespace Chatom\Http\Controllers;

use Chatom\Contracts\Chatable;
use Chatom\Exceptions\NotAMemberException;
use Chatom\Http\Middleware\ResolveChatomUser;
use Chatom\Support\Config;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;

/**
 * Thin base for the chatom HTTP access layer. It owns only the cross-cutting
 * plumbing every controller needs: pulling the ResolveChatomUser-stashed actor
 * out of the request attribute, resolving route-bound channels/messages through
 * the panel-aware services (never Eloquent directly), and turning a failed policy
 * check into the canonical NotAMemberException (mapped to 403). No business logic.
 */
abstract class Controller extends BaseController
{
    /**
     * The acting Chatable resolved by the ResolveChatomUser middleware. Protected
     * routes are guaranteed to have it (the middleware 401s otherwise).
     */
    protected function actor(Request $request): Chatable
    {
        /** @var Chatable $actor */
        $actor = $request->attributes->get(ResolveChatomUser::ATTRIBUTE);

        return $actor;
    }

    /**
     * The optional panel selector carried on the request (query/body), null for
     * the default panel.
     */
    protected function panel(Request $request): ?string
    {
        $panel = $request->input('panel');

        return is_string($panel) && $panel !== '' ? $panel : null;
    }

    /**
     * Turn a policy boolean into a 403 when it denies. Keeps the controllers a
     * single readable line; the access decision lives in the policy.
     *
     * @throws NotAMemberException
     */
    protected function authorizeOrFail(bool $allowed, string $message = 'This action is unauthorized.'): void
    {
        if (! $allowed) {
            throw new NotAMemberException($message);
        }
    }

    protected function paginationLimit(Request $request): ?int
    {
        $limit = $request->input('limit');

        if (! is_numeric($limit)) {
            return null;
        }

        return min((int) $limit, Config::paginationMax());
    }

    protected function cursor(Request $request): ?string
    {
        $cursor = $request->input('cursor');

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }
}
