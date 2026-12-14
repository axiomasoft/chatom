<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Tests\Unit;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\ChatomHistorySource;
use AgenTools\Chatom\Contracts\TenantMapping;
use AgenTools\Chatom\Contracts\VisibilityPolicy;
use AgenTools\Ports\HistorySource;
use AgenTools\TestKit\HistorySourceContractTest;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Data\Page;
use Composer\Autoload\ClassLoader;
use DateTimeImmutable;

foreach (ClassLoader::getRegisteredLoaders() as $loader) {
    $root = dirname(__DIR__, 4);
    $loader->addPsr4('AgenTools\\Chatom\\', $root.'/integrations/agentools-chatom/src/');
    $loader->addPsr4('AgenTools\\Chatom\\Tests\\', $root.'/integrations/agentools-chatom/tests/');

    if (! interface_exists(HistorySource::class, false) || ! class_exists(HistorySourceContractTest::class, false)) {
        $candidates = array_filter([
            getenv('AGENTOOLS_SDK_PATH') ?: null,
            $root.'/vendor/agentools/sdk',
            dirname($root).'/agentools/php',
        ]);

        if (is_file($root.'/.git')) {
            $gitFile = (string) file_get_contents($root.'/.git');
            if (preg_match('/^gitdir:\s*(.+?)\/\.git\/worktrees\//m', $gitFile, $matches) === 1) {
                $candidates[] = dirname(trim($matches[1])).'/agentools/php';
            }
        }

        foreach ($candidates as $sdkRoot) {
            if (is_dir($sdkRoot.'/src')) {
                $loader->addPsr4('AgenTools\\', $sdkRoot.'/src/');
                if (is_dir($sdkRoot.'/testkit')) {
                    $loader->addPsr4('AgenTools\\TestKit\\', $sdkRoot.'/testkit/');
                }

                break;
            }
        }
    }
}

final class ChatomHistorySourceTest extends HistorySourceContractTest
{
    private SpaceId $space;

    private ChannelId $channel;

    private ActorRef $viewer;

    private ActorRef $human;

    /** @var array<string, array{view: MessageView, snapshot: MessageSnapshot, visibility: MessageReadVisibility}> */
    private array $store = [];

    /** @var array<string, bool> */
    private array $policyDenied = [];

    private int $nextSeq = 0;

    private ChatomHistorySource $historySource;

    protected function setUp(): void
    {
        parent::setUp();

        $this->space = SpaceId::from('default');
        $this->channel = ChannelId::from('00000000-0000-4000-8000-000000000100');
        $this->viewer = ActorRef::of(AssistantProvider::TYPE, '00000000-0000-4000-8000-000000000200');
        $this->human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000300');
        $this->store = [];
        $this->policyDenied = [];
        $this->nextSeq = 0;

        $storeRef = &$this->store;
        $policyDeniedRef = &$this->policyDenied;

        $reader = new class($storeRef) implements ViewerMessageReader
        {
            /** @param array<string, array{view: MessageView, snapshot: MessageSnapshot, visibility: MessageReadVisibility}> $store */
            public function __construct(private array &$store) {}

            public function history(ViewerMessageHistory $query): Page
            {
                $items = [];
                foreach ($this->store as $entry) {
                    $view = $entry['view'];
                    if ($view->channel->value !== $query->channel->value) {
                        continue;
                    }
                    if ($view->status->isHiddenFromStream() || $entry['visibility'] !== MessageReadVisibility::Visible) {
                        continue;
                    }
                    $items[] = $view;
                }

                usort($items, static fn (MessageView $a, MessageView $b): int => $b->position <=> $a->position);

                return new Page($items, null);
            }

            public function visibilityOf(SpaceId $space, ActorRef $viewer, array $references): array
            {
                $result = [];
                foreach ($references as $ref) {
                    $entry = $this->store[$ref->message->value] ?? null;
                    if ($entry === null || $entry['view']->channel->value !== $ref->channel->value) {
                        $result[$ref->message->value] = MessageReadVisibility::Missing;

                        continue;
                    }
                    $result[$ref->message->value] = $entry['view']->status->isHiddenFromStream()
                        ? MessageReadVisibility::Withheld
                        : $entry['visibility'];
                }

                return $result;
            }
        };

        $snapshots = new class($storeRef) implements MessageSnapshotReader
        {
            /** @param array<string, array{view: MessageView, snapshot: MessageSnapshot, visibility: MessageReadVisibility}> $store */
            public function __construct(private array &$store) {}

            public function find(SpaceId $space, MessageId $id): ?MessageSnapshot
            {
                return $this->store[$id->value]['snapshot'] ?? null;
            }

            public function findMany(SpaceId $space, array $ids): array
            {
                $rows = [];
                foreach ($ids as $id) {
                    if (isset($this->store[$id->value])) {
                        $rows[] = $this->store[$id->value]['snapshot'];
                    }
                }

                return $rows;
            }
        };

        $policy = new class($policyDeniedRef) implements VisibilityPolicy
        {
            /** @param array<string, bool> $denied */
            public function __construct(private array &$denied) {}

            public function isMessageVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, MessageId $messageId): bool
            {
                return ! ($this->denied[$messageId->value] ?? false);
            }

            public function isEventVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, string $kind, string $payloadRef): bool
            {
                return ! ($this->denied[$payloadRef] ?? false);
            }
        };

        $tenantMapping = new class implements TenantMapping
        {
            public function matches(?string $nativeTenant, ExecutionContext $context): bool
            {
                return false;
            }

            public function parseCanonical(string $rawTenant): string
            {
                return str_starts_with($rawTenant, 'org-')
                    ? 'org:'.substr($rawTenant, 4)
                    : $rawTenant;
            }
        };

        $this->historySource = new ChatomHistorySource(
            space: $this->space,
            viewer: $this->viewer,
            reader: $reader,
            snapshots: $snapshots,
            visibilityPolicy: $policy,
            tenantMapping: $tenantMapping,
            tenant: 'org-00000000-0000-4000-8000-000000000999',
        );
    }

    protected function source(): HistorySource
    {
        return $this->historySource;
    }

    protected function conversationKey(): string
    {
        return 'chatom:'.$this->channel->value;
    }

    protected function appendMessage(string $bodyRef, string $visibility): int
    {
        $seq = ++$this->nextSeq;
        $id = sprintf('00000000-0000-4000-8000-%012d', $seq);
        $this->putMessage($id, $seq, $bodyRef, $visibility === 'hidden' ? MessageStatus::Hidden : MessageStatus::Sent);

        return $seq;
    }

    public function testRecentOmitsHiddenMessagesAndTriggerVisibilityCheckReturnsFalse(): void
    {
        $first = $this->appendMessage('public-1', 'visible');
        $hiddenSeq = $this->appendMessage('moderated-secret', 'hidden');
        $hiddenId = sprintf('00000000-0000-4000-8000-%012d', $hiddenSeq);
        $visibleSeq = $this->appendMessage('public-2', 'visible');
        $visibleId = sprintf('00000000-0000-4000-8000-%012d', $visibleSeq);

        $recent = $this->historySource->recent($this->conversationKey());
        self::assertSame([$first, $visibleSeq], array_column($recent, 'seq'));
        self::assertSame(['public-1', 'public-2'], array_column($recent, 'body_ref'));

        self::assertTrue($this->historySource->isTriggerStillVisible($this->channel->value, $visibleId));
        self::assertFalse($this->historySource->isTriggerStillVisible($this->channel->value, $hiddenId));

        // Retroactively hiding the trigger message via host VisibilityPolicy flips visibility to false.
        $this->policyDenied[$visibleId] = true;
        self::assertFalse($this->historySource->isTriggerStillVisible($this->channel->value, $visibleId));
        self::assertSame([$first], array_column($this->historySource->recent($this->conversationKey()), 'seq'));
    }

    public function testReadFailsClosedWhenPinnedMessageIsHiddenRetroactively(): void
    {
        $first = $this->appendMessage('trigger-msg', 'visible');
        $firstId = sprintf('00000000-0000-4000-8000-%012d', $first);

        $snapshot = $this->historySource->snapshot($this->conversationKey());
        self::assertSame($first, $snapshot['history_cursor']);
        self::assertSame('org:00000000-0000-4000-8000-000000000999', $this->historySource->canonicalTenant());

        // Hide message 1 after snapshot was pinned: reading the old revision must fail, never substitute.
        $this->putMessage($firstId, $first, 'trigger-msg', MessageStatus::Hidden, revision: 2);

        $this->expectException(BridgeFailure::class);
        $this->expectExceptionMessage('HISTORY_REVISION_MISMATCH');
        $this->historySource->read($this->conversationKey(), $snapshot['history_cursor'], $snapshot['source_revision']);
    }

    public function testRecentOmitsMessageWhoseSnapshotBecameHiddenUnderRace(): void
    {
        $first = $this->appendMessage('visible-1', 'visible');
        $raced = $this->appendMessage('raced-hidden', 'visible');
        $racedId = sprintf('00000000-0000-4000-8000-%012d', $raced);

        // Simulate concurrent moderation hiding the snapshot while view still appears visible.
        $existing = $this->store[$racedId];
        $this->store[$racedId]['snapshot'] = new MessageSnapshot(
            id: $existing['snapshot']->id,
            channel: $existing['snapshot']->channel,
            sender: $existing['snapshot']->sender,
            type: MessageType::Regular,
            status: MessageStatus::Hidden,
            content: $existing['snapshot']->content,
            body: $existing['snapshot']->body,
            silent: false,
            parent: null,
            threadRoot: null,
            replyTo: null,
            position: $raced,
            revision: 2,
            createdAt: $existing['snapshot']->createdAt,
            updatedAt: $existing['snapshot']->updatedAt,
            editedAt: null,
        );

        $recent = $this->historySource->recent($this->conversationKey());
        self::assertSame([$first], array_column($recent, 'seq'));
        self::assertFalse($this->historySource->isTriggerStillVisible($this->channel->value, $racedId));
    }

    private function putMessage(string $id, int $seq, string $body, MessageStatus $status, int $revision = 1): void
    {
        $now = new DateTimeImmutable('2026-12-14T12:00:00+00:00');
        $doc = MessageDocument::fromPlainText($body);
        $messageId = MessageId::from($id);

        $view = new MessageView(
            id: $messageId,
            channel: $this->channel,
            sender: $this->human,
            type: MessageType::Regular,
            status: $status,
            content: $doc,
            body: $body,
            silent: false,
            replyTo: null,
            parent: null,
            reactions: [],
            clientMessageId: null,
            position: $seq,
            revision: $revision,
            extraData: null,
            nodes: [],
            contributions: [],
            extra: [],
            editedAt: null,
            createdAt: $now,
            updatedAt: $now,
            senderKind: ActorKind::Human,
        );

        $snapshot = new MessageSnapshot(
            id: $messageId,
            channel: $this->channel,
            sender: $this->human,
            type: MessageType::Regular,
            status: $status,
            content: $doc,
            body: $body,
            silent: false,
            parent: null,
            threadRoot: null,
            replyTo: null,
            position: $seq,
            revision: $revision,
            createdAt: $now,
            updatedAt: $now,
            editedAt: null,
        );

        $this->store[$id] = [
            'view' => $view,
            'snapshot' => $snapshot,
            'visibility' => $status->isHiddenFromStream()
                ? MessageReadVisibility::Withheld
                : MessageReadVisibility::Visible,
        ];
    }
}
