<?php

declare(strict_types=1);

namespace Chatom\Http\Concerns;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Attributes\Spi;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Internal\ScopeResolver;
use Illuminate\Http\Request;

/**
 * Request plumbing shared by HTTP controllers: the authenticated actor, the
 * optional space selector, and cursor pagination. Access decisions stay in the
 * authorizer; this trait only turns a boolean into the matching domain exception.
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
