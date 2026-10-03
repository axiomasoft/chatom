# Focused repair review of your P09.1 RED finding

Review ONLY whether the reported known NAT64/6to4 embedded IPv4 bypass is fixed. Owner-selected model grok-4.7, effort high. Read-only supplied-code review. Return GREEN or RED with at most 250 words and any concrete remaining defect in this repair. The rest of the implementation was independently reviewed in the previous round; do not repeat its full review.

Accepted strategy: deny ENTIRE standard prefixes 64:ff9b::/96, 64:ff9b:1::/48 and 2002::/16, including embedded PUBLIC IPv4. Translated egress support is explicitly excluded and this compatibility restriction is documented in webhooks guide and UPGRADING. Direct IPv4, mapped/compatible IPv6 normalization and native IPv6 remain as before. No custom gateway detection is added.

Before repair, regressions produced 23 failures: public/profile allowances, config overlap, second-resolution answers, redirects and doctor. After adding the 3 CIDRs the full package suite result is attached below.

Previous actual finding:
# P09.1 independent Grok 4.7/high review

Session: 01a102a5-7b3d-7ae2-9ea5-e9fe17233211

**RED**

**Embedded IPv4 bypasses the egress deny.** `EgressNetwork::normalize()` (lines 48–55) peels only `::ffff:0:0/96` and `::/96`. `alwaysDenied()` (lines 124–137) and `overlapsDeny()` (lines 105–122) compare that result to `ALWAYS_DENY_CIDRS`. `publicAddress()` (lines 139–145) then treats anything else that passes PHP’s priv/res flags as public. `WebhookEgress::classify()` (lines 123–131) allows a public address on every profile, including implicit `public`.

Trigger: a webhook host (or redirect hop) resolves only to an RFC 6052 NAT64 address such as `64:ff9b::a9fe:a9fe` (169.254.169.254), `64:ff9b::10.0.0.1`, or `64:ff9b:1::` with the IPv4 split around the u-bit, or to 6to4 `2002:a9fe:a9fe::` / `2002:0a00:0001::`. Compile accepts the same ranges as `allowed_private_cidrs` (`EgressProfilesSection.php` lines 36–39). Doctor stays quiet when that answer sits in the profile CIDR.

Impact: on a host that routes the well-known NAT64 prefix (IPv6-only subnets, DNS64), delivery goes to metadata, loopback, link-local, or RFC1918 with no egress profile. 6to4 is the same policy hole where `2002::/16` is routed. Mapped and compatible forms do not take this path.

Fix: decode the embedded IPv4 and run that address through `alwaysDenied` / `publicAddress` / profile CIDR checks, leaving the curl pin as the original answer. Cover `64:ff9b::/96` (IPv4 in the last 32 bits), `64:ff9b:1::/48` (RFC 6052 layout, u-bit at octet 8), and `2002::/16` (IPv4 in bits 16–47). In `network()` / `overlapsDeny()`, reject an allow-CIDR whose embedded span intersects `ALWAYS_DENY_CIDRS`; a flat `bits -= 96` is only valid for a /96 embedding. Denying those three prefixes outright also closes it and blocks legitimate DNS64 to public IPv4.


## packages/webhooks/src/Internal/Services/EgressNetwork.php
```php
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
        // Deny complete transition prefixes: embedded IPv4 must not bypass metadata/private checks.
        // https://www.rfc-editor.org/rfc/rfc6052 (well-known NAT64)
        // https://www.rfc-editor.org/rfc/rfc8215 (local-use translation)
        // https://www.rfc-editor.org/rfc/rfc3056 (6to4)
        '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16',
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

```

## packages/webhooks/src/Internal/Services/WebhookEgress.php
```php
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

```

## packages/webhooks/src/Internal/Services/EgressProfileDoctorSlice.php
```php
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

```

## packages/webhooks/src/Internal/Sections/EgressProfilesSection.php
```php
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

```

## packages/webhooks/tests/Unit/EgressProfileTest.php
```php
<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;

function profileEgress(array $addresses): WebhookEgress
{
    return new WebhookEgress(new class($addresses) implements DnsResolver
    {
        public function __construct(private array $addresses) {}

        public function resolve(string $host): array
        {
            return $this->addresses;
        }
    });
}

it('requires both a profile CIDR and its optional host allowlist for private egress', function (): void {
    $profile = new EgressProfile('corp', ['10.20.0.0/16'], ['hooks.internal']);

    expect(profileEgress(['10.20.1.5'])->inspect('https://hooks.internal/hook', $profile)->allowed)->toBeTrue()
        ->and(profileEgress(['10.21.0.1'])->inspect('https://hooks.internal/hook', $profile)->reason)->toBe('address_denied')
        ->and(profileEgress(['10.20.1.5'])->inspect('https://other.internal/hook', $profile)->allowed)->toBeFalse()
        ->and(profileEgress(['10.20.1.5'])->inspect('https://hooks.internal/hook', EgressProfile::public())->allowed)->toBeFalse()
        ->and(profileEgress(['93.184.216.34'])->inspect('https://other.test/hook', $profile)->allowed)->toBeTrue();
});

it('always denies metadata and reserved addresses even under an adversarial broad profile', function (string $ip): void {
    $profile = new EgressProfile('adversarial', ['0.0.0.0/0', '::/0'], []);
    $literal = str_contains($ip, ':') ? '['.$ip.']' : $ip;

    expect(profileEgress([$ip])->inspect('https://hooks.test/hook', $profile)->reason)->toBe('address_denied')
        ->and(profileEgress([])->inspect('https://'.$literal.'/hook', $profile)->reason)->toBe('address_denied');
})->with([
    '169.254.169.254', 'fd00:ec2::254', 'fd00:ec2::23', '100.100.100.200',
    '168.63.129.16', 'fd20:ce::254', '192.0.0.192', '::ffff:169.254.169.254',
    '::ffff:a9fe:a9fe', '0:0:0:0:0:ffff:a9fe:a9fe', '::169.254.169.254',
    '127.0.0.1', '::1', '0.0.0.0', '::', 'fe80::1', '224.0.0.1', 'ff02::1', '192.0.2.1',
]);

it('always denies metadata hostnames even when DNS returns a public address', function (string $host): void {
    expect(profileEgress(['93.184.216.34'])->inspect('https://'.$host.'/hook', new EgressProfile('corp', ['10.20.0.0/16'], []))->reason)
        ->toBe('address_denied');
})->with(['metadata.google.internal', 'METADATA.GOOGLE.INTERNAL', 'metadata.goog', 'metadata.tencentyun.com', 'instance-data', 'instance-data.ec2.internal']);

it('denies IPv4 translation and transition addresses before public or profile allowances', function (string $ip): void {
    foreach ([EgressProfile::public(), new EgressProfile('adversarial', ['::/0'], [])] as $profile) {
        expect(profileEgress([$ip])->inspect('https://hooks.test/hook', $profile)->reason)->toBe('address_denied')
            ->and(profileEgress([])->inspect('https://['.$ip.']/hook', $profile)->reason)->toBe('address_denied');
    }
})->with([
    '64:ff9b::a9fe:a9fe', '64:ff9b::a00:1', '64:ff9b::5db8:d822',
    '64:ff9b:1:a9fe:a9:fe00::', '64:ff9b:1:5db8:d8:2200::',
    '2002:a9fe:a9fe::', '2002:0a00:0001::', '2002:5db8:d822::',
]);

it('normalizes mapped and compatible IPv6 before profile matching and formats IPv6 URLs', function (): void {
    $corp = new EgressProfile('corp', ['10.20.0.0/16', 'fd12:3456::/48'], []);
    expect(profileEgress([])->inspect('https://[::ffff:a14:105]/hook', $corp)->allowed)->toBeTrue()
        ->and(profileEgress([])->inspect('https://[::a14:105]/hook', $corp)->allowed)->toBeTrue()
        ->and(profileEgress([])->inspect('https://[fd12:3456::5]/hook', $corp)->url)->toBe('https://[fd12:3456::5]/hook');
});

it('rejects invalid or unsafe profile configuration during compilation', function (string $name, array $definition): void {
    ChatomConfig::set('chatom-webhooks.egress.profiles', [$name => $definition]);
    expect(fn () => app(EgressProfiles::class))->toThrow(InvalidConfigurationException::class);
})->with([
    ['public', []], ['Bad Name', []], ['corp', ['allowed_private_cidrs' => ['invalid']]],
    ['corp', ['allowed_private_cidrs' => ['10.0.0.0/33']]], ['corp', ['allowed_hosts' => ['*.internal']]],
    ['corp', ['allowed_hosts' => ['metadata.google.internal']]],
    ...array_map(fn (string $cidr): array => ['corp', ['allowed_private_cidrs' => [$cidr]]], [
        '0.0.0.0/0', '169.254.0.0/16', 'fd00::/8', '100.100.100.0/24', '168.63.129.16/32',
        'fd20:ce::254/128', '192.0.0.192/32', '::ffff:169.254.169.254/128', '::/0', 'fe80::/10',
        '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16',
        '64:ff9b::a9fe:a9fe/128', '64:ff9b:1:a9fe:a9:fe00::/128', '2002:a9fe:a9fe::/48',
    ]),
]);

it('compiles a named private profile and keeps public implicit', function (): void {
    ChatomConfig::set('chatom-webhooks.egress.profiles', ['corp' => [
        'allowed_private_cidrs' => ['10.20.0.0/16', 'fd12:3456::/48'], 'allowed_hosts' => ['HOOKS.INTERNAL'],
    ]]);
    $policy = app(EgressProfiles::class);
    expect($policy->profile('corp')->hosts)->toBe(['hooks.internal'])
        ->and($policy->profile(null)->name)->toBe('public')
        ->and($policy->profile('missing'))->toBeNull();
});

it('denies metadata returned by the second DNS resolution under a broad profile', function (string $address): void {
    $dns = new class($address) implements DnsResolver
    {
        private int $calls = 0;

        public function __construct(private string $address) {}

        public function resolve(string $host): array
        {
            return ++$this->calls === 1 ? ['93.184.216.34'] : [$this->address];
        }
    };
    expect((new WebhookEgress($dns))->inspect('https://hooks.test/hook', new EgressProfile('adversarial', ['0.0.0.0/0'], []))->reason)
        ->toBe('address_denied');
})->with(['168.63.129.16', '64:ff9b::a9fe:a9fe', '64:ff9b:1:a9fe:a9:fe00::', '2002:a9fe:a9fe::']);

```

## Relevant feature regressions
```php
it('suppresses redirects to metadata even with an assigned private profile', function (string $destination): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 307, ['Location' => $destination])]);
    $delivery = profileDelivery(profileEndpoint(['egress_profile' => 'corp']));
    (new DeliverWebhook((string) $delivery->getKey()))->handle(app(WebhookDispatcher::class));

    expect($delivery->refresh()->failure_class)->toBe('address_denied')->and($delivery->status)->toBe('suppressed');
    Http::assertSentCount(1);
})->with([
    'https://169.254.169.254/latest/meta-data', 'https://168.63.129.16/', 'https://metadata.google.internal/',
    'https://[64:ff9b::a9fe:a9fe]/', 'https://[64:ff9b:1:a9fe:a9:fe00::]/', 'https://[2002:a9fe:a9fe::]/',
]);

it('doctor denies transition addresses even if a stale profile CIDR covers them', function (string $address): void {
    app()->instance(EgressProfiles::class, new EgressProfiles([
        'adversarial' => new EgressProfile('adversarial', ['::/0'], ['hooks.internal']),
    ]));
    app()->instance(DnsResolver::class, new class($address) implements DnsResolver
    {
        public function __construct(private string $address) {}

        public function resolve(string $host): array
        {
            return [$this->address];
        }
    });
    [$findings] = app(EgressProfileDoctorSlice::class)->slice(app(SpaceDefinitions::class)->get(SpaceId::from('default')));
    expect($findings)->toHaveCount(1)->and($findings[0]->severity)->toBe('error');
})->with(['64:ff9b::a9fe:a9fe', '64:ff9b:1:a9fe:a9:fe00::', '2002:a9fe:a9fe::']);


```

## Package test output
```text

  [30;42;1m PASS [39;49;22m[39m Tests\Unit\DeliveryLabelGuardTest[39m
  [32;1m✓[39;22m[90m [39m[90mit omits unknown delivery failure classes and never labels SIG-CORR[39m[90m [39m [90m0.01s[39m  

  [90mTests:[39m    [33;1m2 skipped[39;22m[90m,[39m[39m [39m[32;1m174 passed[39;22m[90m (588 assertions)[39m
  [90mDuration:[39m [39m5.45s[39m
  [90mRandom Order Seed:[39m [39m1791047276[39m

```
