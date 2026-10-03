Review this code as an independent security reviewer. Output a verdict GREEN/ATTENTION/RED and only actionable findings with file/line, trigger, impact, fix. No tools, no plan, no edits. Owner requested Grok 4.7 review of P09.1: private webhook egress only via config-named CIDR profiles; metadata/link-local/loopback/reserved always denied (including mapped/compatible IPv6, all DNS resolutions and redirects); assign profile requires Gate ability or operator, finite trusted_global scope, revision bump and actor/from/to audit; V1 immutable, new reversible V2 step discards old grants. Unknown profile suppresses delivery. Doctor checks each host has DNS answers only within profile CIDRs and outside deny set. Review concrete defects, not hypothetical warnings. The redirect loop calls DeliveryGate::egress(endpoint,$next) on every hop; HTTP redirects are disabled and CURLOPT_RESOLVE pins checked answers, with bracketed IPv6 hosts/addresses. Core AuditRecorder is defined to write on the default application's connection; audit and endpoint may be on different space connections by design. All affected tests and root composer checks are green. Sources:

FILE packages/webhooks/src/Internal/Services/EgressNetwork.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

/** Shared binary address policy for config compilation, delivery and diagnostics. */
final class EgressNetwork
{
    public const array ALWAYS_DENY_CIDRS = [
        // Special-use, loopback, link-local, documentation and multicast/reserved networks.
        // https://www.iana.org/assignments/iana-ipv4-special-registry/iana-ipv4-special-registry.xhtml
        // https://www.iana.org/assignments/iana-ipv6-special-registry/iana-ipv6-special-registry.xhtml
        '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '192.0.2.0/24',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', 'fe80::/10', 'ff00::/8', '100::/64', '2001:db8::/32', 'fec0::/10',
        // https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/instancedata-data-retrieval.html
        'fd00:ec2::254/128',
        // https://docs.aws.amazon.com/eks/latest/userguide/pod-identities.html
        'fd00:ec2::23/128',
        // https://docs.cloud.google.com/compute/docs/metadata/querying-metadata
        'fd20:ce::254/128',
        // https://www.alibabacloud.com/help/en/ecs/user-guide/view-instance-metadata/
        '100.100.100.200/32',
        // https://learn.microsoft.com/en-us/azure/virtual-network/what-is-ip-address-168-63-129-16
        '168.63.129.16/32',
        // https://docs.oracle.com/cloud-machine/latest/stcomputecs/ELUSE/GUID-D0905B84-1B6D-4058-BA3D-4F7385B062C1.htm
        '192.0.0.192/32',
    ];

    public const array ALWAYS_DENY_HOSTS = [
        // https://docs.cloud.google.com/compute/docs/metadata/querying-metadata
        'metadata.google.internal', 'metadata.goog',
        // https://cloud.tencent.com/document/product/213/4934
        'metadata.tencentyun.com',
        // https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/ec2-instance-metadata.html
        'instance-data', 'instance-data.ec2.internal',
    ];

    public static function normalize(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton($ip);

        if (strlen($packed) === 16 && (
            substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff"
            || (substr($packed, 0, 12) === str_repeat("\0", 12)
                && substr($packed, 12) !== str_repeat("\0", 4)
                && substr($packed, 12) !== "\0\0\0\x01")
        )) {
            $packed = substr($packed, 12);
        }

        return inet_ntop($packed);
    }

    /** @return array{string, int}|null packed network and prefix length */
    private static function network(string $cidr): ?array
    {
        $parts = explode('/', $cidr);

        if (count($parts) !== 2 || preg_match('/^(0|[1-9][0-9]{0,2})$/D', $parts[1]) !== 1
            || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton($parts[0]);
        $bits = (int) $parts[1];

        if ($bits > strlen($packed) * 8) {
            return null;
        }

        $normalized = inet_pton((string) self::normalize($parts[0]));

        if (strlen($normalized) !== strlen($packed)) {
            if ($bits < 96) {
                return null;
            }

            $bits -= 96;
            $packed = $normalized;
        }

        return [$packed, $bits];
    }

    public static function validCidr(string $cidr): bool
    {
        return self::network($cidr) !== null;
    }

    public static function contains(string $cidr, string $ip): bool
    {
        $network = self::network($cidr);
        $normalized = self::normalize($ip);

        return $network !== null && $normalized !== null
            && self::samePrefix(inet_pton($normalized), $network[0], $network[1]);
    }

    public static function overlapsDeny(string $cidr): bool
    {
        $network = self::network($cidr);

        if ($network === null) {
            return true;
        }

        foreach (self::ALWAYS_DENY_CIDRS as $denied) {
            $other = self::network($denied);

            if ($other !== null && self::samePrefix($network[0], $other[0], min($network[1], $other[1]))) {
                return true;
            }
        }

        return false;
    }

    public static function alwaysDenied(string $ip): bool
    {
        if (self::normalize($ip) === null) {
            return true;
        }

        foreach (self::ALWAYS_DENY_CIDRS as $cidr) {
            if (self::contains($cidr, $ip)) {
                return true;
            }
        }

        return false;
    }

    public static function publicAddress(string $ip): bool
    {
        $ip = self::normalize($ip);

        return $ip !== null && ! self::contains('100.64.0.0/10', $ip)
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function samePrefix(string $packed, string $network, int $bits): bool
    {
        if (strlen($packed) !== strlen($network)) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;

        if ($bytes > 0 && substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }
}

FILE packages/webhooks/src/Internal/Services/WebhookEgress.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Internal\Settings\EgressProfile;

/**
 * HTTPS egress policy. DNS is injected so checks never open a socket themselves.
 * Every non-public address needs an explicit profile; metadata is always denied.
 * A second resolution that differs is treated as rebinding.
 */
final class WebhookEgress
{
    public function __construct(
        private readonly DnsResolver $dns,
    ) {}

    public function inspect(string $url, EgressProfile $profile): EgressDecision
    {
        $parsed = $this->parse($url);

        if ($parsed instanceof EgressDecision) {
            return $parsed;
        }

        if (in_array($parsed['host'], EgressNetwork::ALWAYS_DENY_HOSTS, true)) {
            return EgressDecision::deny(SuppressionReason::AddressDenied->value);
        }

        $first = $this->classify(host: $parsed['host'], profile: $profile);

        if ($first instanceof EgressDecision) {
            return $first;
        }

        $second = $this->classify(host: $parsed['host'], profile: $profile);

        if ($second instanceof EgressDecision) {
            return $second;
        }

        if ($first !== $second) {
            return EgressDecision::deny(SuppressionReason::RebindingDenied->value);
        }

        $pin = $first[0];
        $port = $parsed['port'];
        $authority = str_contains($parsed['host'], ':') ? '['.$parsed['host'].']' : $parsed['host'];
        $normalized = 'https://'.$authority.($port === 443 ? '' : ':'.$port).$parsed['path'];

        return EgressDecision::allow(url: $normalized, host: $parsed['host'], port: $port, pin: $pin);
    }

    /**
     * @return array{host: string, port: int, path: string}|EgressDecision
     */
    private function parse(string $url): array|EgressDecision
    {
        if (str_contains($url, '@')) {
            return EgressDecision::deny(SuppressionReason::UserinfoDenied->value);
        }

        if (preg_match('/[\s\\\\]/', $url) === 1 || str_contains($url, '%00')) {
            return EgressDecision::deny(SuppressionReason::UrlAmbiguous->value);
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return EgressDecision::deny(SuppressionReason::UrlAmbiguous->value);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return EgressDecision::deny(SuppressionReason::UserinfoDenied->value);
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';

        if ($scheme !== 'https') {
            return EgressDecision::deny(SuppressionReason::SchemeDenied->value);
        }

        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
        $host = trim($host, '[]');

        if ($host === '' || str_ends_with($host, '.') || preg_match('/^\d+$/', $host) === 1 || preg_match('/(^|\.)0\d/', $host) === 1) {
            return EgressDecision::deny(SuppressionReason::UrlAmbiguous->value);
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : 443;

        if ($port !== 443) {
            return EgressDecision::deny(SuppressionReason::PortDenied->value);
        }

        $path = (string) ($parts['path'] ?? '/');

        if (isset($parts['query']) && $parts['query'] !== '') {
            $path .= '?'.$parts['query'];
        }

        return ['host' => $host, 'port' => $port, 'path' => $path];
    }

    /**
     * @return list<string>|EgressDecision
     */
    private function classify(string $host, EgressProfile $profile): array|EgressDecision
    {
        $literal = $this->literal($host);
        $addresses = $literal !== null ? [$literal] : $this->dns->resolve($host);
        $addresses = array_values(array_unique($addresses));
        sort($addresses);

        if ($addresses === []) {
            return EgressDecision::deny(SuppressionReason::DnsFailed->value);
        }

        foreach ($addresses as $ip) {
            if (EgressNetwork::alwaysDenied($ip)) {
                return EgressDecision::deny(SuppressionReason::AddressDenied->value);
            }

            if (! EgressNetwork::publicAddress($ip) && ! $this->profileAllows($profile, $host, $ip)) {
                return EgressDecision::deny(SuppressionReason::AddressDenied->value);
            }
        }

        return $addresses;
    }

    private function literal(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return $host;
    }

    private function profileAllows(EgressProfile $profile, string $host, string $ip): bool
    {
        if ($profile->name === 'public' || ($profile->hosts !== [] && ! in_array($host, $profile->hosts, true))) {
            return false;
        }

        foreach ($profile->cidrs as $cidr) {
            if (EgressNetwork::contains($cidr, $ip)) {
                return true;
            }
        }

        return false;
    }
}

FILE packages/webhooks/src/Internal/Services/DeliveryGate.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;

/**
 * Rechecks the current endpoint before any HTTP attempt. A revision, disable,
 * revocation, or scope change suppresses the snapshotted delivery.
 */
final class DeliveryGate
{
    public function __construct(
        private readonly WebhookEgress $egress,
        private readonly EgressProfiles $policy,
    ) {}

    public function denial(WebhookDelivery $delivery, WebhookEndpoint $endpoint): ?string
    {
        if ($endpoint->revoked_at !== null) {
            return SuppressionReason::EndpointRevoked->value;
        }

        if (! $endpoint->is_active) {
            return SuppressionReason::EndpointDisabled->value;
        }

        $snapshot = $delivery->destination_revision;
        $current = $endpoint->getKey().':'.(int) ($endpoint->revision ?? 1);

        if (is_string($snapshot) && $snapshot !== '' && $snapshot !== $current) {
            return SuppressionReason::DestinationRevised->value;
        }

        if (! in_array($delivery->event, $endpoint->events, true)) {
            return SuppressionReason::EventUnsubscribed->value;
        }

        if (! $this->scopeAllows($endpoint)) {
            return SuppressionReason::ScopeDenied->value;
        }

        return null;
    }

    public function scopeAllows(WebhookEndpoint $endpoint): bool
    {
        $scope = (string) ($endpoint->delivery_scope ?? DeliveryScope::Storage->value);

        if ($scope === DeliveryScope::TrustedGlobal->value) {
            return $this->finiteAllowlist($endpoint->scope_allowlist) !== [];
        }

        return ! (bool) $endpoint->allow_cross_scope;
    }

    /**
     * @return list<string>
     */
    public function finiteAllowlist(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $ids = [];

        foreach ($raw as $id) {
            if (! is_string($id) || $id === '' || $id === '*' || str_contains($id, '*')) {
                return [];
            }

            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    public function egress(WebhookEndpoint $endpoint, ?string $url = null): EgressDecision
    {
        $profile = $this->policy->profile($endpoint->egress_profile);

        if ($profile === null) {
            return EgressDecision::deny(SuppressionReason::EgressProfileUnknown->value);
        }

        if ($profile->name !== 'public' && ((string) $endpoint->delivery_scope !== DeliveryScope::TrustedGlobal->value
            || $this->finiteAllowlist($endpoint->scope_allowlist) === [])) {
            return EgressDecision::deny(SuppressionReason::ScopeDenied->value);
        }

        return $this->egress->inspect(url: $url ?? (string) $endpoint->url, profile: $profile);
    }
}

FILE packages/webhooks/src/Internal/Services/EndpointAudience.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Create, update, disable, revoke, and rotate an endpoint. Scope and URL
 * changes bump the destination revision so older deliveries are suppressed.
 */
final class EndpointAudience
{
    public function __construct(
        private readonly DeliveryGate $gate,
        private readonly WebhookEgress $egress,
        private readonly AuditRecorder $audits,
        private readonly WebhookDeliveryPolicy $policy,
        private readonly EgressProfiles $profiles,
        private readonly SpaceTransactions $transactions,
    ) {}

    /**
     * @param  list<string>  $events
     * @param  list<string>|null  $dataAllowlist
     * @param  list<string>|null  $scopeAllowlist
     */
    public function create(
        string $url,
        array $events,
        string $secret,
        DeliveryScope $scope,
        ?string $space = null,
        ?string $storageConnection = null,
        ?array $dataAllowlist = null,
        ?array $scopeAllowlist = null,
    ): WebhookEndpoint {
        $this->assertEvents($events);
        $this->assertSecret($secret);
        $allowlist = $this->assertScope(
            scope: $scope,
            scopeAllowlist: $scopeAllowlist,
        );
        $this->assertUrl(url: $url, profile: EgressProfile::public());

        $storageSpace = app(SpaceDefinitions::class)->get(SpaceId::from($space ?? 'default'));

        $endpoint = WebhookStorage::endpoint($storageSpace)->newQuery()->create([
            'url' => $url,
            'events' => $events,
            'data_allowlist' => $dataAllowlist,
            'signing_secret' => $secret,
            'secret_version' => 1,
            'is_active' => true,
            'revision' => 1,
            'space' => $space ?? 'default',
            'storage_connection' => $storageConnection,
            'delivery_scope' => $scope->value,
            'scope_allowlist' => $allowlist,
            'allow_cross_scope' => $scope === DeliveryScope::TrustedGlobal,
            'egress_profile' => null,
        ]);
        $this->auditEndpoint($endpoint, 'created');

        return $endpoint;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(WebhookEndpoint $endpoint, array $changes): WebhookEndpoint
    {
        $scope = isset($changes['delivery_scope'])
            ? DeliveryScope::from((string) $changes['delivery_scope'])
            : DeliveryScope::from((string) ($endpoint->delivery_scope ?? DeliveryScope::Storage->value));
        $events = $changes['events'] ?? $endpoint->events;
        $url = isset($changes['url']) ? (string) $changes['url'] : (string) $endpoint->url;
        $scopeAllowlist = array_key_exists('scope_allowlist', $changes)
            ? $changes['scope_allowlist']
            : $endpoint->scope_allowlist;

        if (! is_array($events)) {
            throw new InvalidArgumentException('event_allowlist_required');
        }

        /** @var list<string> $events */
        $this->assertEvents($events);
        $allowlist = $this->assertScope(
            scope: $scope,
            scopeAllowlist: is_array($scopeAllowlist) ? $scopeAllowlist : null,
        );

        if ($this->profile($endpoint->egress_profile)->name !== 'public' && $scope !== DeliveryScope::TrustedGlobal) {
            throw new InvalidArgumentException('private_egress_requires_trusted_global');
        }

        $this->assertUrl(
            url: $url,
            profile: $this->profile($endpoint->egress_profile),
        );

        $endpoint->forceFill([
            'url' => $url,
            'events' => $events,
            'data_allowlist' => array_key_exists('data_allowlist', $changes)
                ? $changes['data_allowlist']
                : $endpoint->data_allowlist,
            'delivery_scope' => $scope->value,
            'scope_allowlist' => $allowlist,
            'allow_cross_scope' => $scope === DeliveryScope::TrustedGlobal,
            'storage_connection' => array_key_exists('storage_connection', $changes)
                ? $changes['storage_connection']
                : $endpoint->storage_connection,
            'space' => array_key_exists('space', $changes) ? $changes['space'] : $endpoint->space,
            'revision' => ((int) $endpoint->revision) + 1,
        ])->save();

        $updated = $endpoint->refresh();
        $this->auditEndpoint($updated, 'rescope');

        return $updated;
    }

    public function assignEgressProfile(WebhookEndpoint $endpoint, ?string $profile, ActorRef $by, bool $operator = false): WebhookEndpoint
    {
        $space = $this->storageSpace($endpoint);

        return $this->transactions->run($space, function () use ($endpoint, $profile, $by, $operator): WebhookEndpoint {
            /** @var WebhookEndpoint $current */
            $current = $endpoint->newQuery()->lockForUpdate()->findOrFail($endpoint->getKey());

            if (! $operator && ! Gate::allows('chatom.webhooks.manage-egress', [$current, $profile])) {
                throw new AuthorizationException('egress_profile_assignment_denied');
            }

            $resolved = $this->profile($profile);

            if ($resolved->name !== 'public' && ((string) $current->delivery_scope !== DeliveryScope::TrustedGlobal->value
                || $this->gate->finiteAllowlist($current->scope_allowlist) === [])) {
                throw new InvalidArgumentException('private_egress_requires_trusted_global');
            }

            $from = $current->egress_profile;
            $current->forceFill(['egress_profile' => $profile, 'revision' => ((int) $current->revision) + 1])->save();
            $this->audits->record(new AuditRecord(
                action: AuditAction::Endpoint,
                actor: $by,
                target: ['endpoint_id' => (string) $current->getKey(), 'from' => $from, 'to' => $profile],
                outcome: 'egress_profile_changed',
                occurredAt: new DateTimeImmutable,
            ));

            return $endpoint->refresh();
        });
    }

    private function profile(?string $name): EgressProfile
    {
        return $this->profiles->profile($name) ?? throw new InvalidArgumentException('egress_profile_unknown');
    }

    private function storageSpace(WebhookEndpoint $endpoint): SpaceId
    {
        foreach (app(SpaceDefinitions::class)->all() as $space) {
            if ($space->connectionName() === $endpoint->getConnection()->getName()
                && $space->table('webhook_endpoints') === $endpoint->getTable()) {
                return $space->spaceId();
            }
        }

        throw new InvalidArgumentException('egress_profile_storage_unknown');
    }

    public function disable(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        $endpoint->forceFill(['is_active' => false])->save();
        $disabled = $endpoint->refresh();
        $this->auditEndpoint($disabled, 'disabled');

        return $disabled;
    }

    public function revoke(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        $endpoint->forceFill([
            'is_active' => false,
            'revoked_at' => now(),
        ])->save();
        $revoked = $endpoint->refresh();
        $this->auditEndpoint($revoked, 'revoked');

        return $revoked;
    }

    public function rotateSecret(WebhookEndpoint $endpoint, string $secret): WebhookEndpoint
    {
        $this->assertSecret($secret);
        $version = (int) ($endpoint->secret_version ?? 1);

        $endpoint->forceFill([
            'previous_signing_secret' => $endpoint->signing_secret,
            'previous_secret_version' => $version,
            'previous_secret_expires_at' => now()->addSeconds($this->policy->rotationWindowSeconds),
            'signing_secret' => $secret,
            'secret_version' => $version + 1,
            'revision' => ((int) $endpoint->revision) + 1,
        ])->save();

        return $endpoint->refresh();
    }

    private function auditEndpoint(WebhookEndpoint $endpoint, string $outcome): void
    {
        $this->audits->record(new AuditRecord(
            action: AuditAction::Endpoint,
            actor: ActorRef::of('system', 'endpoint'),
            target: [
                'endpoint_id' => (string) $endpoint->getKey(),
                'action' => $outcome,
            ],
            outcome: $outcome,
            occurredAt: new DateTimeImmutable,
        ));
    }

    /**
     * @param  list<string>  $events
     */
    private function assertEvents(array $events): void
    {
        if ($events === []) {
            throw new InvalidArgumentException('event_allowlist_required');
        }

        foreach ($events as $event) {
            if ($event === '') {
                throw new InvalidArgumentException('event_allowlist_required');
            }
        }
    }

    private function assertSecret(string $secret): void
    {
        if ($secret === '') {
            throw new InvalidArgumentException('secret_required');
        }
    }

    /**
     * @param  list<string>|null  $scopeAllowlist
     * @return list<string>|null
     */
    private function assertScope(DeliveryScope $scope, ?array $scopeAllowlist): ?array
    {
        if ($scope !== DeliveryScope::TrustedGlobal) {
            return null;
        }

        $finite = $this->gate->finiteAllowlist($scopeAllowlist);

        if ($finite === []) {
            throw new InvalidArgumentException('finite_scope_required');
        }

        return $finite;
    }

    private function assertUrl(string $url, EgressProfile $profile): void
    {
        $decision = $this->egress->inspect(url: $url, profile: $profile);

        if (! $decision->allowed) {
            throw new InvalidArgumentException((string) $decision->reason);
        }
    }
}

FILE packages/webhooks/src/Internal/Sections/EgressProfilesSection.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Webhooks\Internal\Services\EgressNetwork;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;

final class EgressProfilesSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-webhooks.egress';
    }

    public function settingsClass(): string
    {
        return EgressProfiles::class;
    }

    public function compile(ConfigReader $config): EgressProfiles
    {
        return new EgressProfiles(
            profiles: $config->each('profiles', static function (ConfigReader $entry, string $name): EgressProfile {
                if ($name === 'public' || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $name) !== 1) {
                    $entry->fail('', 'requires a valid profile name other than public');
                }

                $cidrs = $entry->stringList('allowed_private_cidrs', [], doc: 'Private CIDRs permitted by this profile; no overlap with always-denied networks.');
                $hosts = $entry->stringList('allowed_hosts', [], doc: 'Exact private destination hosts; an empty list imposes only the CIDR restriction.');

                foreach ($cidrs as $cidr) {
                    if (! EgressNetwork::validCidr($cidr) || EgressNetwork::overlapsDeny($cidr)) {
                        $entry->fail('allowed_private_cidrs', 'invalid CIDR or overlap with an always-denied network');
                    }
                }

                $hosts = array_map(strtolower(...), $hosts);

                foreach ($hosts as $host) {
                    if ((filter_var($host, FILTER_VALIDATE_IP) === false && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false)
                        || str_contains($host, '*') || str_ends_with($host, '.') || in_array($host, EgressNetwork::ALWAYS_DENY_HOSTS, true)) {
                        $entry->fail('allowed_hosts', 'requires an exact host outside the always-denied host set');
                    }
                }

                return new EgressProfile($name, $cidrs, $hosts);
            }, doc: 'Named operator-managed private egress profiles; public is implicit and reserved.'),
        );
    }
}

FILE packages/webhooks/src/Internal/Settings/EgressProfile.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Settings;

/** Compiled operator configuration; endpoints may reference only its name. */
final readonly class EgressProfile
{
    /**
     * @param  list<string>  $cidrs
     * @param  list<string>  $hosts
     */
    public function __construct(
        public string $name,
        public array $cidrs,
        public array $hosts,
    ) {}

    public static function public(): self
    {
        return new self('public', [], []);
    }
}

FILE packages/webhooks/src/Internal/Settings/EgressProfiles.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Settings;

final readonly class EgressProfiles
{
    /** @param array<string, EgressProfile> $profiles */
    public function __construct(public array $profiles) {}

    public function profile(?string $name): ?EgressProfile
    {
        return $name === null || $name === 'public' ? EgressProfile::public() : ($this->profiles[$name] ?? null);
    }
}

FILE packages/webhooks/src/Internal/Console/EgressProfileCommand.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Console;

use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Operator authority, with the same revision and audit operation as the Gate path. */
final class EgressProfileCommand extends Command
{
    protected $signature = 'chatom:webhooks:egress-profile
        {endpoint : Endpoint identifier in the selected space}
        {profile? : Configured profile name, or public}
        {--clear : Restore the implicit public profile}
        {--space=default : Space owning the endpoint ledger}';

    protected $description = 'Assign or clear an audited webhook egress profile';

    public function handle(EndpointAudience $audience, EgressProfiles $policy, SpaceDefinitions $spaces): int
    {
        $name = $this->argument('profile');

        if (($this->option('clear') && $name !== null) || (! $this->option('clear') && $name === null)) {
            $this->error('Specify one profile or --clear.');

            return self::FAILURE;
        }

        $profile = $this->option('clear') ? null : (string) $name;

        if ($policy->profile($profile) === null) {
            $this->error('egress_profile_unknown');

            return self::FAILURE;
        }

        $space = $spaces->get(SpaceId::from((string) $this->option('space')));
        $endpoint = WebhookStorage::endpoint($space)->newQuery()->find($this->argument('endpoint'));

        if ($endpoint === null) {
            $this->error('endpoint_not_found');

            return self::FAILURE;
        }

        try {
            $audience->assignEgressProfile($endpoint, $profile, ActorRef::of('system', 'cli'), operator: true);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('egress_profile_changed');

        return self::SUCCESS;
    }
}

FILE packages/webhooks/src/Internal/Services/EgressProfileDoctorSlice.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;

final readonly class EgressProfileDoctorSlice implements HealthCheck
{
    public function __construct(private EgressProfiles $policy, private DnsResolver $dns) {}

    public function code(): string
    {
        return 'DOC-EGRESS';
    }

    public function slice(Space $space): array
    {
        $findings = [];

        foreach ($this->policy->profiles as $profile) {
            foreach ($profile->hosts as $host) {
                $literal = EgressNetwork::normalize($host);
                $addresses = $literal !== null ? [$literal] : $this->dns->resolve($host);
                $valid = $addresses !== [] && ! in_array($host, EgressNetwork::ALWAYS_DENY_HOSTS, true);

                foreach ($addresses as $ip) {
                    $covered = false;

                    foreach ($profile->cidrs as $cidr) {
                        $covered = $covered || EgressNetwork::contains($cidr, $ip);
                    }

                    $valid = $valid && $covered && ! EgressNetwork::alwaysDenied($ip);
                }

                if (! $valid) {
                    $findings[] = new DoctorFinding(
                        code: 'DOC-EGRESS-001',
                        severity: 'error',
                        slice: $this->code(),
                        message: 'Egress profile ['.$profile->name.'] has an unresolved or disallowed host.',
                        remediation: 'Check chatom-webhooks.egress.profiles and its DNS answers against allowed_private_cidrs.',
                    );
                }
            }
        }

        return [$findings, ['profile_count' => count($this->policy->profiles)]];
    }
}

FILE packages/webhooks/src/Internal/Schema/Steps/V2/ReplacePrivateNetworkFlag.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Schema\Steps\V2;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Fail closed: old private grants are discarded, never translated to profiles. */
final class ReplacePrivateNetworkFlag implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('webhook_endpoints', static function (Blueprint $table): void {
            $table->string('egress_profile', 64)->nullable();
            $table->dropColumn('allow_private_network');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->alter('webhook_endpoints', static function (Blueprint $table): void {
            $table->boolean('allow_private_network')->default(false);
            $table->dropColumn('egress_profile');
        });
    }
}

FILE packages/core/src/Audit/Internal/DatabaseAuditRecorder.php
<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Telemetry\Internal\Services\Redactor;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Durable A24 trail on the application connection. Target keys are allow-listed;
 * bodies, secrets, and viewer projections never persist.
 */
final readonly class DatabaseAuditRecorder implements AuditRecorder
{
    /**
     * @var list<string>
     */
    private const array TARGET_KEYS = [
        'channel_id',
        'message_id',
        'member_id',
        'endpoint_id',
        'topic_id',
        'post_id',
        'role',
        'previous_role',
        'action',
        'reason_code',
        'projection',
        'space',
        'range_digest',
        'checkpoint',
        'event_id',
        'destination_revision',
        'count',
        'from',
        'to',
    ];

    public function __construct(
        private ConnectionInterface $connection,
        private string $table = 'chatom_audit_records',
    ) {}

    public function record(AuditRecord $record): void
    {
        $this->connection->table($this->table)->insert([
            'id' => $record->id ?? (string) Str::uuid(),
            'action' => $record->action->value,
            'actor_type' => $record->actor->type,
            'actor_id' => $record->actor->id,
            'target' => json_encode(self::target($record->target), JSON_THROW_ON_ERROR),
            'outcome' => $record->outcome,
            'correlation_id' => $record->correlationId,
            'occurred_at' => $record->occurredAt->format('Y-m-d H:i:s'),
        ]);
    }

    public function recorded(): array
    {
        return $this->connection->table($this->table)
            ->orderBy('occurred_at')
            ->get()
            ->map(fn (object $row): AuditRecord => new AuditRecord(
                action: AuditAction::from((string) $row->action),
                actor: ActorRef::of((string) $row->actor_type, (string) $row->actor_id),
                target: is_string($row->target)
                    ? (array) json_decode($row->target, true, 512, JSON_THROW_ON_ERROR)
                    : (array) $row->target,
                outcome: (string) $row->outcome,
                occurredAt: new DateTimeImmutable((string) $row->occurred_at),
                correlationId: $row->correlation_id !== null ? (string) $row->correlation_id : null,
                id: (string) $row->id,
            ))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, string|null>
     */
    public static function target(array $target): array
    {
        $clean = [];

        foreach ($target as $key => $value) {
            if (! in_array($key, self::TARGET_KEYS, true)) {
                continue;
            }

            if ($value === null && in_array($key, ['from', 'to'], true)) {
                $clean[$key] = null;

                continue;
            }

            if (! is_scalar($value) || $value === '') {
                continue;
            }

            $clean[$key] = (string) $value;
        }

        /** @var array<string, mixed> $redacted */
        $redacted = Redactor::fields($clean);

        $out = [];

        foreach ($redacted as $key => $value) {
            if ((is_string($value) && $value !== '[redacted]') || ($value === null && in_array($key, ['from', 'to'], true))) {
                $out[(string) $key] = $value;
            }
        }

        return $out;
    }
}
