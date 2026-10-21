<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Tests\Support;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Illuminate\Http\Request;

/** Default actor provider for package tests that use lightweight Actor doubles. */
final readonly class TestActorProvider implements ActorProvider
{
    use ProvidesTestActorType;

    public function resolveById(string|int $id): Actor
    {
        return new TestActor((string) $id);
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}
