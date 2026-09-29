<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;

/**
 * HTTPS egress policy. DNS is injected so checks never open a socket themselves.
 * Every address must be public unless this destination revision is trusted.
 * A second resolution that differs is treated as rebinding.
 */
final class WebhookEgress
{
    public function __construct(
        private readonly DnsResolver $dns,
    ) {}

    public function inspect(string $url, bool $allowPrivate): EgressDecision
    {
        $parsed = $this->parse($url);

        if ($parsed instanceof EgressDecision) {
            return $parsed;
        }

        $first = $this->classify(host: $parsed['host'], allowPrivate: $allowPrivate);

        if ($first instanceof EgressDecision) {
            return $first;
        }

        $second = $this->classify(host: $parsed['host'], allowPrivate: $allowPrivate);

        if ($second instanceof EgressDecision) {
            return $second;
        }

        if ($first !== $second) {
            return EgressDecision::deny(SuppressionReason::RebindingDenied->value);
        }

        $pin = $first[0];
        $port = $parsed['port'];
        $normalized = 'https://'.$parsed['host'].($port === 443 ? '' : ':'.$port).$parsed['path'];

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
    private function classify(string $host, bool $allowPrivate): array|EgressDecision
    {
        $literal = $this->literal($host);
        $addresses = $literal !== null ? [$literal] : $this->dns->resolve($host);
        $addresses = array_values(array_unique($addresses));
        sort($addresses);

        if ($addresses === []) {
            return EgressDecision::deny(SuppressionReason::DnsFailed->value);
        }

        foreach ($addresses as $ip) {
            if (! $allowPrivate && $this->isDeniedAddress($ip)) {
                return EgressDecision::deny(SuppressionReason::AddressDenied->value);
            }

            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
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

    private function isDeniedAddress(string $ip): bool
    {
        $mapped = $this->mappedV4($ip);

        if ($mapped !== null) {
            $ip = $mapped;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $this->isDeniedV4($ip) || filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            ) === false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            ) === false;
        }

        return true;
    }

    private function isDeniedV4(string $ip): bool
    {
        $packed = inet_pton($ip);

        if ($packed === false) {
            return true;
        }

        $ranges = [
            ['0.0.0.0', 8],
            ['10.0.0.0', 8],
            ['100.64.0.0', 10],
            ['127.0.0.0', 8],
            ['169.254.0.0', 16],
            ['172.16.0.0', 12],
            ['192.0.0.0', 24],
            ['192.0.2.0', 24],
            ['192.168.0.0', 16],
            ['198.18.0.0', 15],
            ['198.51.100.0', 24],
            ['203.0.113.0', 24],
            ['224.0.0.0', 4],
            ['240.0.0.0', 4],
        ];

        foreach ($ranges as [$network, $bits]) {
            $net = inet_pton($network);

            if ($net !== false && $this->samePrefix($packed, $net, $bits)) {
                return true;
            }
        }

        return false;
    }

    private function samePrefix(string $packed, string $network, int $bits): bool
    {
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

    private function mappedV4(string $ip): ?string
    {
        if (! str_starts_with(strtolower($ip), '::ffff:')) {
            return null;
        }

        $tail = substr($ip, 7);

        return filter_var($tail, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $tail : null;
    }
}
