<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Contract;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Members\Enums\MemberRole;
use Chatom\Testkit\Contracts\OperationContractTestCase;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Contracts\DatabaseEffects;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;

final class CreateTopicOperationContractTest extends OperationContractTestCase
{
    use RefreshDatabase;

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, AttachmentsServiceProvider::class, ForumServiceProvider::class];
    }

    protected function prepareOperation(): void
    {
        $provider = new class implements ActorProvider
        {
            public function type(): string
            {
                return 'user';
            }

            public function kind(): ActorKind
            {
                return ActorKind::Human;
            }

            public function resolveMany(array $ids): array
            {
                return (new TestActorProvider)->resolveMany($ids);
            }

            public function recognizes(Actor $actor): bool
            {
                return $actor instanceof TestActor;
            }

            public function fromRequest(Request $request): ?Actor
            {
                return new TestActor('denied-author');
            }
        };
        ChatomConfig::set('chatom.actors.providers', [$provider::class]);
        $this->app->instance($provider::class, $provider);
        ChatomConfig::set('chatom-forum.creator_role', MemberRole::Guest->value);
    }

    protected function performUnauthorizedOperation(): TestResponse
    {
        return $this->postJson(route('chatom.forum.topics.store'), ['title' => 'Denied topic', 'body' => 'Denied first post']);
    }

    protected function effects(): array
    {
        return DatabaseEffects::snapshot($this->app['db']->connection());
    }
}
