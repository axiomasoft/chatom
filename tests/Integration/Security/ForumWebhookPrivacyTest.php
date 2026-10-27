<?php

declare(strict_types=1);

namespace Chatom\Tests\Events;

use Chatom\Forum\Tests\Support\ForumEventTestCase;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\WebhooksServiceProvider;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

final class ForumWebhookPrivacyTest extends ForumEventTestCase
{
    protected function chatomProviders(): array
    {
        return [...parent::chatomProviders(), WebhooksServiceProvider::class];
    }

    public static function anonymousSharedFacts(): array
    {
        return [
            'vote, full data' => ['vote.changed', null],
            'vote, allowlisted data' => ['vote.changed', ['topic_id', 'score']],
            'hide, full data' => ['post.hidden', null],
            'hide, allowlisted data' => ['post.hidden', ['topic_id', 'status']],
        ];
    }

    #[DataProvider('anonymousSharedFacts')]
    public function test_private_delivery_actor_metadata_never_reaches_shared_http_bodies_or_retries(string $name, ?array $allowlist): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        Http::fake(['https://hooks.test/events' => Http::sequence()->push('', 503)->push('', 200)]);
        app()->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));
        $wire = 'chatom.forum.'.$name;
        WebhookStorage::endpoint($space)->newQuery()->create([
            'space' => 'forum',
            'url' => 'https://hooks.test/events',
            'events' => [$wire],
            'data_allowlist' => $allowlist,
            'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
            'is_active' => true,
        ]);
        $this->prepare($name);
        $this->perform($name);

        $outbox = $this->rows()->where('event', $wire)->sole();
        $fact = json_decode($outbox->payload, true, flags: JSON_THROW_ON_ERROR);
        $delivery = WebhookStorage::delivery($space)->newQuery()->where('event', $wire)->sole();
        $snapshot = $delivery->payload;
        $actor = $name === 'vote.changed' ? $this->member : $this->owner;
        expect($snapshot)->toBeSameJson($fact)
            ->and($snapshot['__integration']['actor'])->toBeSameJson(['type' => 'user', 'id' => $actor->getChatomId()])
            ->and($snapshot['envelope'])->not->toHaveKey('chatomactor')
            ->and($delivery->event_id)->toBe($outbox->event_id);

        $expected = $snapshot['envelope'];

        if ($allowlist !== null) {
            $expected['data'] = array_intersect_key($expected['data'], array_flip($allowlist));
        }
        $job = new DeliverWebhook((string) $delivery->getKey(), $space->spaceId());
        $job->handle(app(WebhookDispatcher::class));
        expect($delivery->refresh()->status)->toBe('retryable');
        $this->travelTo($delivery->next_retry_at->copy()->addSecond());
        $job->handle(app(WebhookDispatcher::class));
        expect($delivery->refresh()->status)->toBe('delivered')
            ->and($delivery->attempts)->toBe(2)
            ->and($delivery->payload)->toBeSameJson($snapshot);
        Http::assertSentCount(2);

        foreach (Http::recorded() as [$request]) {
            $body = $request->body();
            expect(json_decode($body, true, flags: JSON_THROW_ON_ERROR))->toBeSameJson($expected)
                ->and($request->header('webhook-id'))->toBe([$outbox->event_id]);
            foreach (['__integration', 'chatomactor', $this->member->getChatomId(), $this->owner->getChatomId(),
                'private body', 'private note', 'spam', 'my_vote', 'voter'] as $private) {
                expect($body)->not->toContain($private);
            }
        }
    }
}
