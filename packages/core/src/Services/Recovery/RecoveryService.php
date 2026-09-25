<?php

declare(strict_types=1);

namespace Chatom\Services\Recovery;

use Chatom\Contracts\Recovery\RecoveryReader;
use Chatom\Data\Recovery\RecoveryRequest;
use Chatom\Panels\PanelRegistry;
use Chatom\Pipeline\OperationContext;
use Chatom\Telemetry\Signals;
use Illuminate\Contracts\Container\Container;

/**
 * One transport-neutral snapshot. It does not paginate history, move the
 * private read mark, or promise replay from a checkpoint.
 */
final class RecoveryService
{
    public const SCHEMA = 1;

    public const FRESH_SECONDS = 900;

    public const REPLACEMENT = [
        'channel',
        'members',
        'messages',
        'reactions',
        'pins',
        'extensions',
        'viewer',
    ];

    public function __construct(
        private readonly RecoveryReader $reader,
        private readonly Container $container,
        private readonly Signals $signals,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(OperationContext $context, RecoveryRequest $request): array
    {
        if ($context->channelId !== $request->channelId) {
            return $this->clear($context, $request, 'scope_mismatch');
        }

        if (! $this->connectionMatches($context)) {
            return $this->clear($context, $request, 'connection_mismatch');
        }

        $read = $this->reader->read(
            panelId: $context->panelId,
            channelId: $request->channelId,
            actorId: (string) $context->actor->getChatomId(),
            messageLimit: $request->messageLimit,
        );

        if ($read['found'] !== true) {
            $reason = $context->panelId !== 'default' ? 'cross_panel' : 'not_found';

            return $this->clear($context, $request, $reason);
        }

        if ($read['active_member'] !== true) {
            $this->signals->recoveryFail(outcome: 'unauthorized');

            return $this->clear($context, $request, 'not_member');
        }

        $verdict = $this->checkpointVerdict($request->presentedCheckpoint, $context);

        if ($verdict === 'version_mismatch' || $verdict === 'expired') {
            $this->signals->recoveryFail(outcome: $verdict);
        }

        return [
            'disposition' => 'replace',
            'reason' => null,
            'schema' => self::SCHEMA,
            'checkpoint_verdict' => $verdict,
            'checkpoint' => $this->issueCheckpoint($context),
            'replacement' => self::REPLACEMENT,
            'history_continuation' => $read['history_continuation'],
            'viewer' => [
                'last_read_position' => $read['viewer_read_position'],
            ],
            'channel' => $read['channel'],
            'members' => $read['members'],
            'removed_member_ids' => $read['removed_member_ids'],
            'messages' => $read['messages'],
            'reactions' => $read['reactions'],
            'pins' => $read['pins'],
            'extensions' => $read['extensions'],
            'high_position' => $read['high_position'],
            'core_only' => $context->capabilities === [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function clear(OperationContext $context, RecoveryRequest $request, string $reason): array
    {
        return [
            'disposition' => 'clear',
            'reason' => $reason,
            'schema' => self::SCHEMA,
            'checkpoint_verdict' => $this->checkpointVerdict($request->presentedCheckpoint, $context),
            'checkpoint' => $this->issueCheckpoint($context),
            'replacement' => self::REPLACEMENT,
            'history_continuation' => null,
            'viewer' => ['last_read_position' => null],
            'channel' => null,
            'members' => [],
            'removed_member_ids' => [],
            'messages' => [],
            'reactions' => [],
            'pins' => [],
            'extensions' => [],
            'high_position' => 0,
            'core_only' => $context->capabilities === [],
        ];
    }

    private function connectionMatches(OperationContext $context): bool
    {
        if (! $this->container->bound(PanelRegistry::class)) {
            return true;
        }

        $registry = $this->container->make(PanelRegistry::class);

        if (! $registry->has($context->panelId)) {
            return false;
        }

        return $registry->get($context->panelId)->connectionName() === $context->connection;
    }

    private function issueCheckpoint(OperationContext $context): string
    {
        return implode('.', [
            'chatom-recovery',
            'v'.self::SCHEMA,
            $context->panelId,
            $context->channelId,
            (string) now()->getTimestamp(),
        ]);
    }

    private function checkpointVerdict(?string $token, OperationContext $context): string
    {
        if ($token === null || $token === '') {
            return 'issued';
        }

        $parts = explode('.', $token);

        if (count($parts) !== 5 || $parts[0] !== 'chatom-recovery' || $parts[1] !== 'v'.self::SCHEMA) {
            return 'version_mismatch';
        }

        if ($parts[2] !== $context->panelId || $parts[3] !== $context->channelId) {
            return 'version_mismatch';
        }

        $issued = (int) $parts[4];

        if ($issued <= 0 || now()->getTimestamp() - $issued > self::FRESH_SECONDS) {
            return 'expired';
        }

        return 'current';
    }
}
