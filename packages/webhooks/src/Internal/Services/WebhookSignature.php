<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use SensitiveParameter;

/**
 * Versioned HMAC over the exact bytes a receiver must verify.
 * P07 may rename headers; this byte sequence is the delivery contract.
 */
final class WebhookSignature
{
    public function __construct(private readonly WebhookDeliveryPolicy $policy) {}

    public const VERSION = 'v1';

    public function canonical(
        string $keyVersion,
        string $timestamp,
        string $deliveryId,
        string $eventId,
        string $destinationRevision,
        string $body,
    ): string {
        return implode("\n", [
            'chatom-webhook-'.self::VERSION,
            $keyVersion,
            $timestamp,
            $deliveryId,
            $eventId,
            $destinationRevision,
            $body,
        ]);
    }

    public function sign(
        #[SensitiveParameter] string $secret,
        string $keyVersion,
        string $timestamp,
        string $deliveryId,
        string $eventId,
        string $destinationRevision,
        string $body,
    ): string {
        $mac = hash_hmac(
            algo: 'sha256',
            data: $this->canonical(
                keyVersion: $keyVersion,
                timestamp: $timestamp,
                deliveryId: $deliveryId,
                eventId: $eventId,
                destinationRevision: $destinationRevision,
                body: $body,
            ),
            key: $secret,
        );

        return self::VERSION.'='.$mac;
    }

    /**
     * @param  list<string>  $seenDeliveryIds
     */
    public function verify(
        string $providedSignature,
        string $keyVersion,
        string $timestamp,
        string $deliveryId,
        string $eventId,
        string $destinationRevision,
        string $body,
        #[SensitiveParameter] string $currentSecret,
        string $currentVersion,
        #[SensitiveParameter] ?string $previousSecret,
        ?string $previousVersion,
        ?int $previousExpiresAt,
        int $now,
        array $seenDeliveryIds,
    ): SignatureVerdict {
        if (in_array($deliveryId, $seenDeliveryIds, true)) {
            return SignatureVerdict::reject('duplicate');
        }

        if ($timestamp === '' || ! ctype_digit($timestamp)) {
            return SignatureVerdict::reject('bad_timestamp');
        }

        $skew = abs($now - (int) $timestamp);

        if ($skew > $this->policy->replayWindowSeconds) {
            return SignatureVerdict::reject('expired');
        }

        $secret = $this->secretForVersion(
            keyVersion: $keyVersion,
            currentSecret: $currentSecret,
            currentVersion: $currentVersion,
            previousSecret: $previousSecret,
            previousVersion: $previousVersion,
            previousExpiresAt: $previousExpiresAt,
            now: $now,
        );

        if ($secret === null) {
            return SignatureVerdict::reject('unknown_key');
        }

        $expected = $this->sign(
            secret: $secret,
            keyVersion: $keyVersion,
            timestamp: $timestamp,
            deliveryId: $deliveryId,
            eventId: $eventId,
            destinationRevision: $destinationRevision,
            body: $body,
        );

        if (! hash_equals($expected, $providedSignature)) {
            return SignatureVerdict::reject('bad_signature');
        }

        return SignatureVerdict::accept();
    }

    private function secretForVersion(
        string $keyVersion,
        #[SensitiveParameter] string $currentSecret,
        string $currentVersion,
        #[SensitiveParameter] ?string $previousSecret,
        ?string $previousVersion,
        ?int $previousExpiresAt,
        int $now,
    ): ?string {
        if ($keyVersion === $currentVersion) {
            return $currentSecret;
        }

        if (
            $previousSecret !== null
            && $previousSecret !== ''
            && $previousVersion !== null
            && $keyVersion === $previousVersion
            && $previousExpiresAt !== null
            && $previousExpiresAt > $now
        ) {
            return $previousSecret;
        }

        return null;
    }
}
