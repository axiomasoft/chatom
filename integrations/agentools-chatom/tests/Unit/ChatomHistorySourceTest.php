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
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Data\AccessDecision;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Data\PaginationLimits;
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
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Data\Page;
use Closure;
use Composer\Autoload\ClassLoader;
use DateTimeImmutable;
use LogicException;
use TypeError;

foreach (ClassLoader::getRegisteredLoaders() as $loader) {
    $root = dirname(__DIR__, 4);
    $loader->addPsr4('AgenTools\\Chatom\\', $root.'/integrations/agentools-chatom/src/', prepend: true);
    $loader->addPsr4('AgenTools\\Chatom\\Tests\\', $root.'/integrations/agentools-chatom/tests/', prepend: true);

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

    private bool $channelAllowed = true;

    /** @var (Closure(MessageId): void)|null */
    private ?Closure $onPolicyCheck = null;

    /** @var (Closure(int): void)|null */
    private ?Closure $onHistoryPage = null;

    /** @var list<int> */
    private array $historyLimitsRequested = [];

    private int $historyPageCalls = 0;

    private int $nextSeq = 0;

    private ViewerMessageReader $reader;

    private MessageSnapshotReader $snapshots;

    private VisibilityPolicy $policy;

    private TenantMapping $tenantMapping;

    private ChannelAccess $channelAccess;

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
        $this->channelAllowed = true;
        $this->onPolicyCheck = null;
        $this->onHistoryPage = null;
        $this->historyLimitsRequested = [];
        $this->historyPageCalls = 0;
        $this->nextSeq = 0;

        $storeRef = &$this->store;
        $policyDeniedRef = &$this->policyDenied;
        $channelAllowedRef = &$this->channelAllowed;
        $onPolicyCheckRef = &$this->onPolicyCheck;
        $onHistoryPageRef = &$this->onHistoryPage;
        $limitsRef = &$this->historyLimitsRequested;
        $pageCallsRef = &$this->historyPageCalls;

        $this->reader = new class($storeRef, $limitsRef, $pageCallsRef, $onHistoryPageRef) implements ViewerMessageReader
        {
            /**
             * @param  array<string, array{view: MessageView, snapshot: MessageSnapshot, visibility: MessageReadVisibility}>  $store
             * @param  list<int>  $limitsRequested
             * @param  (Closure(int): void)|null  $onHistoryPage
             */
            public function __construct(
                private array &$store,
                private array &$limitsRequested,
                private int &$pageCalls,
                private ?Closure &$onHistoryPage,
            ) {}

            public function history(ViewerMessageHistory $query): Page
            {
                $this->pageCalls++;
                $this->limitsRequested[] = $query->limit;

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

                $offset = $query->cursor !== null ? (int) $query->cursor : 0;
                $slice = array_slice($items, $offset, $query->limit);
                $nextOffset = $offset + count($slice);
                $nextCursor = $nextOffset < count($items) ? (string) $nextOffset : null;

                if ($this->onHistoryPage instanceof Closure) {
                    ($this->onHistoryPage)($this->pageCalls);
                }

                return new Page($slice, $nextCursor);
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

        $this->snapshots = new class($storeRef) implements MessageSnapshotReader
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

        $this->policy = new class($policyDeniedRef, $onPolicyCheckRef) implements VisibilityPolicy
        {
            /**
             * @param  array<string, bool>  $denied
             * @param  (Closure(MessageId): void)|null  $onCheck
             */
            public function __construct(private array &$denied, private ?Closure &$onCheck) {}

            public function isMessageVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, MessageId $messageId): bool
            {
                if ($this->onCheck instanceof Closure) {
                    ($this->onCheck)($messageId);
                }

                return ! ($this->denied[$messageId->value] ?? false);
            }

            public function isEventVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, string $kind, string $payloadRef): bool
            {
                return ! ($this->denied[$payloadRef] ?? false);
            }
        };

        $this->tenantMapping = new class implements TenantMapping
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

        $this->channelAccess = new class($channelAllowedRef) implements ChannelAccess
        {
            public function __construct(private bool &$allowed) {}

            public function view(SpaceId $space, ChannelId $channel, ActorRef $actor): bool
            {
                return $this->allowed;
            }

            public function decide(SpaceId $space, ChannelId $channel, ActorRef $actor, GrantableAction $action): AccessDecision
            {
                throw new LogicException('Not used.');
            }

            public function lock(OperationContext $context, ChannelId $channel): LockedChannel
            {
                throw new LogicException('Not used.');
            }

            public function reauthorize(OperationContext $context, LockedChannel $channel, ?GrantableAction $action, ChannelAccessIntent $intent = ChannelAccessIntent::Read): AuthorizedChannel
            {
                throw new LogicException('Not used.');
            }
        };

        $this->historySource = new ChatomHistorySource(
            space: $this->space,
            viewer: $this->viewer,
            reader: $this->reader,
            snapshots: $this->snapshots,
            channelAccess: $this->channelAccess,
            visibilityPolicy: $this->policy,
            tenantMapping: $this->tenantMapping,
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

    public function test_recent_omits_hidden_messages_and_trigger_visibility_check_returns_false(): void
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

    public function test_read_fails_closed_when_pinned_message_is_hidden_retroactively(): void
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

    public function test_concurrent_moderation_inside_policy_callback_is_rejected_across_recent_read_and_trigger_check(): void
    {
        $first = $this->appendMessage('visible-1', 'visible');
        $raced = $this->appendMessage('secret-hidden-during-policy', 'visible');
        $racedId = sprintf('00000000-0000-4000-8000-%012d', $raced);

        // Pin snapshot while both messages are still visible.
        $pinned = $this->historySource->snapshot($this->conversationKey());
        self::assertSame($raced, $pinned['history_cursor']);

        // 1) recent(): moderation hides $racedId INSIDE the host VisibilityPolicy callback while policy returns true.
        $this->onPolicyCheck = function (MessageId $id) use ($racedId, $raced): void {
            if ($id->value === $racedId) {
                $this->putMessage($racedId, $raced, 'secret-hidden-during-policy', MessageStatus::Hidden, revision: 2);
            }
        };

        $recent = $this->historySource->recent($this->conversationKey());
        self::assertSame([$first], array_column($recent, 'seq'));
        self::assertSame(['visible-1'], array_column($recent, 'body_ref'));

        // 2) read(): restore visibility so history() fetches it, then hide INSIDE policy callback -> must fail closed!
        $this->putMessage($racedId, $raced, 'secret-hidden-during-policy', MessageStatus::Sent, revision: 1);
        $readFailed = false;
        try {
            $this->historySource->read($this->conversationKey(), $pinned['history_cursor'], $pinned['source_revision']);
        } catch (BridgeFailure $failure) {
            $readFailed = $failure->reason === 'HISTORY_REVISION_MISMATCH';
        }
        self::assertTrue($readFailed, 'read() must fail closed when moderation hides a message during host policy IO.');

        // 3) isTriggerStillVisible(): restore visibility before call, hide INSIDE policy callback -> must return false!
        $this->putMessage($racedId, $raced, 'secret-hidden-during-policy', MessageStatus::Sent, revision: 1);
        self::assertFalse($this->historySource->isTriggerStillVisible($this->channel->value, $racedId));

        // 4) Channel access revoked inside policy callback -> must also fail closed!
        $this->putMessage($racedId, $raced, 'secret-hidden-during-policy', MessageStatus::Sent, revision: 1);
        $this->onPolicyCheck = function (): void {
            $this->channelAllowed = false;
        };
        self::assertFalse($this->historySource->isTriggerStillVisible($this->channel->value, $racedId));
        $this->channelAllowed = true;
        self::assertSame([], $this->historySource->recent($this->conversationKey()));
    }

    public function test_pagination_limits_are_respected_and_recent_stops_early(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->appendMessage("msg-{$i}", 'visible');
        }

        $bounded = new ChatomHistorySource(
            space: $this->space,
            viewer: $this->viewer,
            reader: $this->reader,
            snapshots: $this->snapshots,
            channelAccess: $this->channelAccess,
            visibilityPolicy: $this->policy,
            tenantMapping: $this->tenantMapping,
            paginationLimits: new PaginationLimits(defaultLimit: 2, maxLimit: 2),
        );

        self::assertSame(2, $bounded->pageLimit());

        $this->historyLimitsRequested = [];
        $this->historyPageCalls = 0;

        $recent = $bounded->recent($this->conversationKey(), limit: 2);
        self::assertSame([5, 6], array_column($recent, 'seq'));
        self::assertSame(['msg-5', 'msg-6'], array_column($recent, 'body_ref'));
        self::assertSame(1, $this->historyPageCalls, 'recent(limit: 2) must stop scanning after collecting 2 eligible messages.');
        self::assertSame([2], $this->historyLimitsRequested);
    }

    public function test_bounded_multi_page_recent_without_host_policy_revalidates_moderated_first_page_message(): void
    {
        $first = $this->appendMessage('visible-1', 'visible');
        $second = $this->appendMessage('withdrawn-during-page-2', 'visible');
        $secondId = sprintf('00000000-0000-4000-8000-%012d', $second);

        $withoutPolicy = new ChatomHistorySource(
            space: $this->space,
            viewer: $this->viewer,
            reader: $this->reader,
            snapshots: $this->snapshots,
            channelAccess: $this->channelAccess,
            visibilityPolicy: null,
            tenantMapping: $this->tenantMapping,
            pageLimit: 1,
        );

        // During retrieval of page 2, native moderation hides page 1's message and advances its revision to 2.
        $this->onHistoryPage = function (int $pageNumber) use ($secondId, $second): void {
            if ($pageNumber === 2) {
                $this->putMessage($secondId, $second, 'withdrawn-during-page-2', MessageStatus::Hidden, revision: 2);
            }
        };

        $recent = $withoutPolicy->recent($this->conversationKey(), limit: 2);
        self::assertSame([$first], array_column($recent, 'seq'));
        self::assertSame(['visible-1'], array_column($recent, 'body_ref'));
        self::assertFalse($withoutPolicy->isTriggerStillVisible($this->channel->value, $secondId));
    }

    public function test_channel_access_is_mandatory_and_denial_fails_closed(): void
    {
        $seq = $this->appendMessage('protected-body', 'visible');
        $msgId = sprintf('00000000-0000-4000-8000-%012d', $seq);

        // Omitting ChannelAccess must be rejected by the constructor (impossible to bypass authorization).
        $omittedRejected = false;
        try {
            /** @phpstan-ignore argument.missing */
            new ChatomHistorySource(
                space: $this->space,
                viewer: $this->viewer,
                reader: $this->reader,
                snapshots: $this->snapshots,
            );
        } catch (TypeError) {
            $omittedRejected = true;
        }
        self::assertTrue($omittedRejected, 'ChatomHistorySource must require ChannelAccess.');

        // Passing null for ChannelAccess must also be rejected.
        $nullRejected = false;
        try {
            /** @phpstan-ignore argument.type */
            new ChatomHistorySource(
                space: $this->space,
                viewer: $this->viewer,
                reader: $this->reader,
                snapshots: $this->snapshots,
                channelAccess: null,
            );
        } catch (TypeError) {
            $nullRejected = true;
        }
        self::assertTrue($nullRejected, 'ChatomHistorySource must reject null ChannelAccess.');

        // Denied ChannelAccess fails closed across recent(), snapshot(), and isTriggerStillVisible().
        $this->channelAllowed = false;
        self::assertSame([], $this->historySource->recent($this->conversationKey()));
        self::assertSame(0, $this->historySource->snapshot($this->conversationKey())['history_cursor']);
        self::assertFalse($this->historySource->isTriggerStillVisible($this->channel->value, $msgId));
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
