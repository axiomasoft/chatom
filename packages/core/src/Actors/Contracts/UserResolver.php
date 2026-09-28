<?php

declare(strict_types=1);

namespace Chatom\Actors\Contracts;

use Illuminate\Http\Request;

/**
 * Resolves the acting Chatable for headless setups, where chatom does not own
 * authentication. Implemented by the consumer against its own auth layer.
 */
interface UserResolver
{
    public function resolveFromRequest(Request $request): ?Chatable;

    public function resolveById(string|int $id): ?Chatable;
}
