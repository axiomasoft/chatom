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

/**
 * @param  array<string, mixed>  $example
 */
function fuzzReport(array $example): void
{
    fwrite(STDERR, 'FUZZ seed='.$example['seed'].' example='.json_encode($example, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
}
