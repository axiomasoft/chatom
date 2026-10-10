<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use SensitiveParameter;

final class EncryptedColumnSecretStore implements WebhookSecretStore
{
    public function __construct(
        private readonly SpaceDefinitions $spaces,
        private readonly SpaceTransactions $transactions,
    ) {}

    public function current(string $endpointId): Secret
    {
        [$endpoint] = $this->endpoint($endpointId);

        return Secret::fromString($endpoint->signing_secret, ($endpoint->secret_version ?? 1));
    }

    public function previous(string $endpointId, DateTimeImmutable $at): ?Secret
    {
        [$endpoint] = $this->endpoint($endpointId);

        if ($endpoint->previous_secret_expires_at === null || $endpoint->previous_secret_expires_at <= $at
            || $endpoint->previous_signing_secret === null) {
            return null;
        }

        return Secret::fromString($endpoint->previous_signing_secret, (int) $endpoint->previous_secret_version);
    }

    public function rotate(string $endpointId, #[SensitiveParameter] Secret $next, DateTimeImmutable $graceUntil): int
    {
        [$endpoint, $space] = $this->endpoint($endpointId);

        return $this->transactions->run($space, function () use ($endpoint, $next, $graceUntil): int {
            /** @var WebhookEndpoint $current */
            $current = $endpoint->newQuery()->tap(static fn (Builder $query) => $query->getQuery()->lockForUpdate())->findOrFail($endpoint->getKey());
            $version = ($current->secret_version ?? 1);
            $current->forceFill([
                'previous_signing_secret' => $current->signing_secret,
                'previous_secret_version' => $version,
                'previous_secret_expires_at' => $graceUntil,
                'signing_secret' => $next->reveal(),
                'secret_version' => $version + 1,
                'revision' => ($current->revision) + 1,
            ])->save();

            return $version + 1;
        });
    }

    /** Endpoint bootstrap uses encrypted columns; external stores are provisioned by the host. */
    public function initialize(WebhookEndpoint $endpoint, #[SensitiveParameter] string $value): void
    {
        $endpoint->setAttribute('signing_secret', $value);
    }

    /** @return array{WebhookEndpoint, SpaceId} */
    private function endpoint(string $id): array
    {
        $found = null;
        $visited = [];

        foreach ($this->spaces->all() as $space) {
            $key = $space->connectionName().':'.$space->table('webhook_endpoints');

            if (isset($visited[$key])) {
                continue;
            }

            $visited[$key] = true;
            $model = WebhookStorage::endpoint($space);
            // Spaces may use different id strategies; an id of another shape cannot be a row of this table.
            $endpoint = $model->acceptsChatomKey($id) ? $model->newQuery()->find($id) : null;

            if ($endpoint instanceof WebhookEndpoint) {
                if ($found !== null) {
                    throw new UnknownWebhookEndpointException;
                }

                $found = [$endpoint, $space->spaceId()];
            }
        }

        return $found ?? throw new UnknownWebhookEndpointException;
    }
}
