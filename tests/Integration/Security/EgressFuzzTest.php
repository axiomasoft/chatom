<?php

declare(strict_types=1);

use Chatom\Tests\Support\Fuzz\Gen;
use Chatom\Tests\Support\Fuzz\Seed;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Services\EgressNetwork;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Internal\Settings\EgressProfile;

pest()->group('database-free');

/**
 * Seeded properties of the egress parser. A failure prints the seed and the example
 * so the same input can be replayed without a shrinker.
 */
it('EgressFuzz keeps inspect total and refuses tainted or non-public pins', function (array $example): void {
    $profile = $example['profile'] === 'corp'
        ? new EgressProfile('corp', ['10.8.0.0/16'], ['hooks.example'])
        : EgressProfile::public();
    $egress = new WebhookEgress(new class($example['addresses']) implements DnsResolver
    {
        /** @param list<string> $addresses */
        public function __construct(private array $addresses) {}

        public function resolve(string $host): array
        {
            return $this->addresses;
        }
    });

    try {
        $decision = $egress->inspect($example['url'], $profile);
    } catch (Throwable $exception) {
        fuzzReport($example);

        throw $exception;
    }

    $url = $example['url'];
    $tainted = str_contains($url, '@') || str_contains($url, '\\') || str_contains($url, "\0") || str_contains($url, '%00');

    if ($tainted || ! $decision->allowed) {
        if ($tainted && $decision->allowed) {
            fuzzReport($example);
        }

        expect($decision->allowed)->toBeFalse();

        return;
    }

    $pin = (string) $decision->pin;
    $inProfile = false;

    foreach ($profile->cidrs as $cidr) {
        $inProfile = $inProfile || EgressNetwork::contains($cidr, $pin);
    }

    $parts = parse_url((string) $decision->url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));

    if ($scheme !== 'https' || $decision->port !== 443 || EgressNetwork::alwaysDenied($pin) || (! EgressNetwork::publicAddress($pin) && ! $inProfile)) {
        fuzzReport($example);
    }

    expect($scheme)->toBe('https')
        ->and($decision->port)->toBe(443)
        ->and(EgressNetwork::alwaysDenied($pin))->toBeFalse()
        ->and(EgressNetwork::publicAddress($pin) || $inProfile)->toBeTrue();

    $again = $egress->inspect((string) $decision->url, $profile);

    if (! $again->allowed || $again->host !== $decision->host || $again->pin !== $decision->pin) {
        fuzzReport($example);
    }

    expect($again->allowed)->toBeTrue()
        ->and($again->host)->toBe($decision->host)
        ->and($again->pin)->toBe($decision->pin);
})->with(fn (): array => Gen::cases(Seed::value(), Seed::cases(), static function (Gen $gen): array {
    $hostile = $gen->oneOf(['none', 'userinfo', 'backslash', 'nul', 'percent']);
    $host = $gen->hostVariant();
    $scheme = $gen->oneOf(['https', 'http', 'HTTPS', 'ftp']);
    $port = $gen->oneOf(['', ':443', ':8443', ':80']);
    $path = $gen->oneOf(['/hook', '/', '/a/b', '']);
    $bareHost = trim($host, '[]');
    $url = match ($hostile) {
        'userinfo' => $scheme.'://user:pass@'.$bareHost.$port.'/hook',
        'backslash' => $scheme.'://example.com/\\evil',
        'nul' => $scheme.'://example.com/hook'."\0",
        'percent' => $scheme.'://example.com/%00',
        default => $scheme.'://'.$host.$port.$path,
    };

    return [
        'seed' => Seed::value(),
        'url' => $url,
        'addresses' => [$gen->oneOf([
            '93.184.216.34', '8.8.8.8', '1.1.1.1', '10.8.1.5', '10.9.1.5',
            '127.0.0.1', '169.254.169.254', '192.0.2.1', '::1', 'fe80::1',
            'fd00:ec2::254', '64:ff9b::1', '2606:4700:4700::1111',
        ])],
        'profile' => $gen->oneOf(['public', 'corp']),
    ];
}));

it('denies the raw NUL EgressFuzz found in a URL', function (): void {
    $egress = new WebhookEgress(new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });

    $decision = $egress->inspect("https://example.com/hook\0", EgressProfile::public());

    expect($decision->allowed)->toBeFalse()
        ->and($decision->reason)->toBe('url_ambiguous');
});

it('denies non-canonical IPs, percent-encoded or IDN hosts, IPv6 zone IDs, and control chars before DNS resolution', function (string $url): void {
    $dnsCalls = 0;
    $egress = new WebhookEgress(new class($dnsCalls) implements DnsResolver
    {
        public function __construct(private int &$calls) {}

        public function resolve(string $host): array
        {
            $this->calls++;

            return ['93.184.216.34'];
        }
    });

    $decision = $egress->inspect($url, EgressProfile::public());

    expect($decision->allowed)->toBeFalse()
        ->and($decision->reason)->toBe('url_ambiguous')
        ->and($dnsCalls)->toBe(0);
})->with([
    'hex integer IPv4' => ['https://0x7f000001/hook'],
    'hex dotted IPv4' => ['https://0x7f.0.0.1/hook'],
    'all-hex dotted IPv4' => ['https://0x7f.0x0.0x0.0x1/hook'],
    'shorthand loopback IPv4' => ['https://127.1/hook'],
    'shorthand metadata IPv4' => ['https://169.254.43518/hook'],
    'percent-encoded host' => ['https://%31%32%37.0.0.1/hook'],
    'unicode fullwidth dot' => ['https://ex。ample.com/hook'],
    'unicode IDN label' => ['https://exämple.com/hook'],
    'IPv6 zone ID percent' => ['https://[fe80::1%25eth0]/hook'],
    'IPv6 zone ID raw' => ['https://[fe80::1%eth0]/hook'],
    'ASCII BEL control char' => ["https://example.com/hook\x07"],
    'ASCII DEL control char' => ["https://example.com/hook\x7f"],
    'bracketed IPv4' => ['https://[93.184.216.34]/hook'],
]);

it('always denies IPv6 benchmarking and ORCHID special-purpose CIDRs', function (string $ip): void {
    $profile = new EgressProfile('adversarial', ['::/0'], []);
    $egress = new WebhookEgress(new readonly class($ip) implements DnsResolver
    {
        public function __construct(private string $ip) {}

        public function resolve(string $host): array
        {
            return [$this->ip];
        }
    });

    expect($egress->inspect('https://hooks.example/hook', $profile)->reason)->toBe('address_denied')
        ->and($egress->inspect('https://['.$ip.']/hook', $profile)->reason)->toBe('address_denied');
})->with([
    'RFC 5180 benchmarking' => ['2001:2::1'],
    'RFC 4843 ORCHID' => ['2001:10::1'],
    'RFC 7343 ORCHIDv2' => ['2001:20::1'],
]);

/**
 * @param  array<string, mixed>  $example
 */
function fuzzReport(array $example): void
{
    fwrite(STDERR, 'FUZZ seed='.$example['seed'].' example='.json_encode($example, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
}
