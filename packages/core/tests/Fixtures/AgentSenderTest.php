<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Messages\Internal\Pipeline\SentMessageRow;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Http\Request;

final readonly class PipelineBotActor implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Echo';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final readonly class PipelineBotProvider implements ActorProvider
{
    public function type(): string
    {
        return 'bot';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Agent;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof PipelineBotActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }

    public function resolveMany(array $ids): array
    {
        return array_combine($ids, array_map(static fn (string $id): PipelineBotActor => new PipelineBotActor($id), $ids));
    }
}

final class CaptureAgentOrigin implements Stage
{
    /** @var list<array{origin: ActorKind, actor: string, message: string}> */
    public static array $observed = [];

    public function handle(OperationContext $context): void
    {
        self::$observed[] = ['origin' => $context->origin(), 'actor' => (string) $context->actor(), 'message' => (string) $context->get(SentMessageRow::class)->message->getKey()];
    }
}
