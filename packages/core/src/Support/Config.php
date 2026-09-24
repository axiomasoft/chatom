<?php

declare(strict_types=1);

namespace Chatom\Support;

use InvalidArgumentException;

/**
 * Typed accessors over the chatom config tree. Models and (later) services read
 * config through these helpers instead of scattering raw config() string keys —
 * one place owns the key names, return types are explicit, and swapping a model
 * or table name stays a config concern (D3/D12). Extended in later units.
 */
final class Config
{
    /**
     * Resolve a default-panel table name by its config key.
     */
    public static function table(string $key): string
    {
        return config("chatom.table_names.{$key}");
    }

    /**
     * Resolve the model FQCN bound to a config key (swappable per D3).
     *
     * @return class-string
     */
    public static function model(string $key): string
    {
        return config("chatom.models.{$key}");
    }

    /**
     * The configured default primary-key strategy key (uuid7|ulid|bigint).
     */
    public static function idStrategy(): string
    {
        return config('chatom.ids.default');
    }

    /**
     * Whether the extra_data jsonb escape hatch is enabled.
     */
    public static function extraDataEnabled(): bool
    {
        return config('chatom.extra_data.enabled');
    }

    /**
     * The raw channel-type presets map (ADR-005), hydrated elsewhere into a
     * ChannelTypeRegistry. Returns an empty map when unset.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function channelTypes(): array
    {
        return config('chatom.channel_types', []);
    }

    /**
     * The raw extension-type definitions map (ADR, Part A1), hydrated elsewhere
     * into an ExtensionRegistry on top of the in-core ExtensionPresets. A slug
     * matching a preset overrides it wholesale; a new slug adds a custom kind.
     * Returns an empty map when unset.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function extensions(): array
    {
        return config('chatom.extensions', []);
    }

    /**
     * The configured driver name for a swappable type (broadcast|storage|push|
     * search|presence), resolved by ChatManager.
     */
    public static function driver(string $type): string
    {
        return config("chatom.drivers.{$type}");
    }

    /**
     * Ephemeral presence TTL in seconds for a kind (heartbeat|typing).
     */
    public static function presenceTtl(string $kind): int
    {
        return config("chatom.presence.{$kind}_ttl");
    }

    /**
     * The filesystem disk the FlysystemStorageDriver writes attachment binaries
     * to. Null lets the driver fall back to the application default disk.
     */
    public static function attachmentsDisk(): ?string
    {
        $disk = config('chatom.attachments.disk');

        return is_string($disk) && $disk !== '' ? $disk : null;
    }

    /**
     * The HTTP request timeout (seconds) for a single webhook delivery POST.
     */
    public static function webhookTimeout(): int
    {
        return (int) config('chatom.webhooks.timeout', 10);
    }

    /**
     * Lease must outlive one HTTP attempt so a live worker is not reclaimed,
     * and it must be a positive bound the sweeper can recover without a callback.
     */
    public static function webhookLeaseSeconds(): int
    {
        $timeout = self::webhookTimeout();
        $lease = (int) config('chatom.webhooks.lease_seconds', $timeout + 30);

        if ($timeout < 1 || $lease <= $timeout) {
            throw new InvalidArgumentException(
                'Webhook lease_seconds must be greater than timeout.',
            );
        }

        return $lease;
    }

    /**
     * The total number of delivery attempts before a webhook delivery is parked
     * as dead (DLQ).
     */
    public static function webhookMaxAttempts(): int
    {
        return (int) config('chatom.webhooks.max_attempts', 5);
    }

    /**
     * The backoff delay (seconds) to wait before retrying after the given 1-based
     * attempt number just failed. Past the configured tail the last entry caps
     * further retries.
     */
    public static function webhookBackoff(int $attempt): int
    {
        /** @var array<int, int> $schedule */
        $schedule = config('chatom.webhooks.backoff', [10, 30, 60, 300]);

        if ($schedule === []) {
            return 0;
        }

        $index = max(0, $attempt - 1);

        return (int) ($schedule[$index] ?? $schedule[array_key_last($schedule)]);
    }

    /**
     * The number of consecutive endpoint failures that flips an endpoint's
     * is_active off (circuit breaker against a permanently broken receiver).
     */
    public static function webhookDisableAfterFailures(): int
    {
        return (int) config('chatom.webhooks.disable_after_failures', 10);
    }

    /**
     * The age in days past which dispatched outbox rows and terminal webhook
     * deliveries are eligible for pruning by chatom:prune.
     */
    public static function webhookRetentionDays(): int
    {
        return (int) config('chatom.webhooks.retention_days', 30);
    }

    public static function webhookReplayWindowSeconds(): int
    {
        return (int) config('chatom.webhooks.replay_window_seconds', 300);
    }

    public static function webhookRotationWindowSeconds(): int
    {
        return (int) config('chatom.webhooks.rotation_window_seconds', 86400);
    }

    public static function webhookMaxRedirects(): int
    {
        return (int) config('chatom.webhooks.max_redirects', 3);
    }

    public static function webhookMaxBodyBytes(): int
    {
        return (int) config('chatom.webhooks.max_body_bytes', 262144);
    }

    /**
     * Hard ceiling on the number of nodes a `content` document may contain. The
     * DocumentValidator/ValidateContent reject past this bound before/inside the
     * deep walk (DoS guard); 0 disables.
     */
    public static function messagesMaxNodes(): int
    {
        return (int) config('chatom.messages.max_nodes', 5000);
    }

    /**
     * Hard ceiling on the serialized (JSON-encoded) `content` size in bytes,
     * enforced by ValidateContent before traversal and mirrored as a `max` rule
     * at the HTTP edge (SendMessageRequest); 0 disables.
     */
    public static function messagesMaxContentBytes(): int
    {
        return (int) config('chatom.messages.max_content_bytes', 65536);
    }

    /**
     * Hard ceiling on the NESTING depth a `content` document may reach. The
     * DocumentValidator rejects (content_invalid:max_depth_exceeded) once the walk
     * descends past this many levels — mirroring the frontend cap (64) so a
     * deeply-nested-but-small doc can't pass the server yet break the client. 0
     * disables the bound.
     */
    public static function messagesMaxDepth(): int
    {
        return (int) config('chatom.messages.max_depth', 64);
    }

    /**
     * Default cursor-pagination page size.
     */
    public static function paginationDefault(): int
    {
        return config('chatom.pagination.default_limit');
    }

    /**
     * Hard upper bound for cursor-pagination page size.
     */
    public static function paginationMax(): int
    {
        return config('chatom.pagination.max_limit');
    }

    /**
     * The HTTP route prefix for chatom's API routes.
     */
    public static function routePrefix(): string
    {
        return config('chatom.route.prefix');
    }

    /**
     * The configured UserResolver FQCN, or null to use the default
     * AuthUserResolver.
     *
     * @return class-string|null
     */
    public static function userResolver(): ?string
    {
        return config('chatom.user.resolver');
    }

    /**
     * The Chatable model used to resolve an acting actor by id, falling back to
     * the application's user model.
     *
     * @return class-string|null
     */
    public static function userModel(): ?string
    {
        return config('chatom.user.model') ?? config('auth.providers.users.model');
    }

    /**
     * The middleware stack applied to chatom's API routes.
     *
     * @return array<int, string>
     */
    public static function routeMiddleware(): array
    {
        return config('chatom.route.middleware', []);
    }

    /**
     * The configured pipe FQCN list for a message pipeline action. Returns an
     * empty list when the action has no configured pipeline.
     *
     * @return array<int, class-string>
     */
    public static function pipeline(string $action): array
    {
        return config("chatom.pipeline.{$action}", []);
    }

    /**
     * The raw list of registered panel provider FQCN (config-cache safe).
     *
     * @return array<int, class-string>
     */
    public static function panels(): array
    {
        return config('chatom.panels', []);
    }

    /**
     * The default-panel provider FQCN, or null when none is configured.
     *
     * @return class-string|null
     */
    public static function defaultPanel(): ?string
    {
        return config('chatom.default_panel');
    }
}
