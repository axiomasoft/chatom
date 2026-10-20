<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Extraction;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Http\Request;

/** The users of the populated installation: integer ids, the caller named by the X-Chatom-Actor header. */
final class RelocationActors implements ActorProvider
{
    use ProvidesTestActorType;

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return is_string($id) && $id !== '' ? $this->resolveById((int) $id) : null;
    }

    public function resolveById(string|int $id): Actor
    {
        return new class((int) $id) implements Actor
        {
            public function __construct(private readonly int $id) {}

            public function getChatomId(): int
            {
                return $this->id;
            }

            public function getChatomName(): string
            {
                return 'User '.$this->id;
            }

            public function getChatomAvatar(): ?string
            {
                return null;
            }
        };
    }
}
