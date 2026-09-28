<?php

declare(strict_types=1);

namespace Chatom\Actors\Contracts;

use Illuminate\Http\Request;

/**
 * Resolves the acting Actor for headless setups, where chatom does not own
 * authentication. Implemented by the consumer against its own auth layer.
 */
interface ActorProvider
{
    public function resolveFromRequest(Request $request): ?Actor;

    public function resolveById(string|int $id): ?Actor;
}
