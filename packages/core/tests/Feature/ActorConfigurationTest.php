<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Exceptions\UnknownActorTypeException;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Core\Tests\Support\TestActor;
use Chatom\Core\Tests\Support\TestActorProvider;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

final class GuardedEloquentActor extends Model implements Actor
{
    #[Override]
    public $incrementing = false;

    #[Override]
    protected $keyType = 'string';

    #[Override]
    protected $guarded = [];

    public function getChatomId(): string|int
    {
        $id = $this->getAttribute('id');

        return is_int($id) || is_string($id) ? $id : '0';
    }

    public function getChatomName(): string
    {
        $name = $this->getAttribute('name');

        return is_string($name) ? $name : 'Unnamed';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final readonly class BotOnlyActorProvider implements ActorProvider
{
    public function type(): string
    {
        return 'bot';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Agent;
    }

    public function resolveMany(array $ids): array
    {
        $resolved = [];
        foreach ($ids as $id) {
            $resolved[$id] = new TestActor('bot-'.$id);
        }

        return $resolved;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof TestActor && str_starts_with($actor->getChatomId(), 'bot-');
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}

it('retains the default Eloquent user provider when configured providers register only non-user types', function (): void {
    $human = new GuardedEloquentActor(['id' => 'user-42', 'name' => 'Alice']);

    $guard = Mockery::mock(Guard::class);
    $guard->shouldReceive('user')->once()->andReturn($human);

    $auth = Mockery::mock(AuthFactory::class);
    $auth->shouldReceive('guard')->once()->with(null)->andReturn($guard);
    app()->instance(AuthFactory::class, $auth);

    ChatomConfig::override([
        'chatom.actors.providers' => [BotOnlyActorProvider::class],
        'chatom.actors.user_model' => GuardedEloquentActor::class,
        'chatom.actors.include_default_user_provider' => true,
        'chatom.actors.guard' => null,
    ]);

    $directory = app(ActorDirectory::class);

    expect($directory->kindOf(ActorRef::of('bot', '1')))->toBe(ActorKind::Agent)
        ->and($directory->kindOf(ActorRef::of('user', 'user-42')))->toBe(ActorKind::Human)
        ->and($directory->refOf($human))->toEqual(ActorRef::of('user', 'user-42'))
        ->and($directory->authenticate(Request::create('/')))->toEqual(ActorRef::of('user', 'user-42'));
});

it('allows a custom user provider to override EloquentUserProvider without duplicate type collisions', function (): void {
    ChatomConfig::override([
        'chatom.actors.providers' => [TestActorProvider::class, BotOnlyActorProvider::class],
        'chatom.actors.include_default_user_provider' => true,
    ]);

    $directory = app(ActorDirectory::class);

    expect($directory->resolve(ActorRef::of('user', '7'))->getChatomId())->toBe('7')
        ->and($directory->resolve(ActorRef::of('bot', '9'))->getChatomId())->toBe('bot-9');
});

it('omits the default user provider when include_default_user_provider is false', function (): void {
    ChatomConfig::override([
        'chatom.actors.providers' => [BotOnlyActorProvider::class],
        'chatom.actors.include_default_user_provider' => false,
    ]);

    $directory = app(ActorDirectory::class);

    expect($directory->kindOf(ActorRef::of('bot', '1')))->toBe(ActorKind::Agent)
        ->and(fn (): ActorKind => $directory->kindOf(ActorRef::of('user', '1')))->toThrow(UnknownActorTypeException::class);
});

it('authenticates HTTP requests via the configured chatom.actors.guard name', function (): void {
    $human = new GuardedEloquentActor(['id' => 'sanctum-7', 'name' => 'Bob']);

    $customGuard = Mockery::mock(Guard::class);
    $customGuard->shouldReceive('user')->once()->andReturn($human);

    $auth = Mockery::mock(AuthFactory::class);
    $auth->shouldReceive('guard')->once()->with('custom_guard')->andReturn($customGuard);
    app()->instance(AuthFactory::class, $auth);

    ChatomConfig::override([
        'chatom.actors.providers' => [],
        'chatom.actors.user_model' => GuardedEloquentActor::class,
        'chatom.actors.guard' => 'custom_guard',
    ]);

    $authenticated = app(ActorDirectory::class)->authenticate(Request::create('/'));

    expect($authenticated)->toEqual(ActorRef::of('user', 'sanctum-7'));
});
