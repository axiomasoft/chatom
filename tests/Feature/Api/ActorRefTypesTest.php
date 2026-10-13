<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Exceptions\UnknownActorTypeException;
use Chatom\Actors\Internal\Services\ActorRegistry;
use Illuminate\Http\Request;

pest()->group('database-free');

final readonly class TypedTestActor implements Actor
{
    public function __construct(public string $type, public string $id) {}

    public function getChatomId(): string|int
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return $this->type.' '.$this->id;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final readonly class TypedTestActorProvider implements ActorProvider
{
    public function __construct(private string $actorType, private ActorKind $actorKind) {}

    public function type(): string
    {
        return $this->actorType;
    }

    public function kind(): ActorKind
    {
        return $this->actorKind;
    }

    public function resolveMany(array $ids): array
    {
        return array_combine($ids, array_map(fn (string $id): TypedTestActor => new TypedTestActor($this->actorType, $id), $ids));
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof TypedTestActor && $actor->type === $this->actorType;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}

it('keeps overlapping ids distinct across actor types', function (): void {
    $directory = new ActorRegistry([
        new TypedTestActorProvider('user', ActorKind::Human),
        new TypedTestActorProvider('bot', ActorKind::Agent),
    ]);
    $user = ActorRef::of('user', 1);
    $bot = ActorRef::of('bot', 1);
    $resolved = $directory->resolveMany([$user, $bot]);

    expect($user->equals($bot))->toBeFalse()
        ->and(array_keys($resolved))->toBe(['user:1', 'bot:1'])
        ->and($resolved['user:1'])->not->toBe($resolved['bot:1'])
        ->and($directory->kindOf($user))->toBe(ActorKind::Human)
        ->and($directory->kindOf($bot))->toBe(ActorKind::Agent);
});

it('rejects actors that no configured provider recognizes', function (): void {
    $directory = new ActorRegistry([
        new TypedTestActorProvider('user', ActorKind::Human),
    ]);

    expect(fn (): ActorRef => $directory->refOf(new TypedTestActor('bot', '1')))
        ->toThrow(UnknownActorTypeException::class);
});
