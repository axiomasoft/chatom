<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;

/**
 * Loaded only after the disposable app's Composer autoload. The packed classmap
 * does not exist when lifecycle.php itself is parsed.
 */
final readonly class LifecycleActor implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Consumer lifecycle';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final class LifecycleActors implements ActorProvider
{
    public function type(): string
    {
        return 'smoke';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveMany(array $ids): array
    {
        return array_combine($ids, array_map(static fn (string|int $id): Actor => new LifecycleActor((string) $id), $ids));
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof LifecycleActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Smoke-Actor');

        return is_string($id) && $id !== '' ? new LifecycleActor($id) : null;
    }
}
