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
        '2001:2::/48', '2001:10::/28', '2001:20::/28',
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
