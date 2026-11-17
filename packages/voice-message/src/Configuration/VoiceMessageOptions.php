<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Configuration;

use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Closed-schema configuration object for `config('chatom-voice-message')`.
 */
#[Api(since: '1.0')]
final readonly class VoiceMessageOptions implements OptionsFactory
{
    /** @var list<string> */
    public const array ALLOWED_KEYS = [
        'probe',
        'waveform',
    ];

    /** @var list<string> */
    private const array PROBE_KEYS = [
        'timeout_seconds',
        'max_bytes',
    ];

    /** @var list<string> */
    private const array WAVEFORM_KEYS = [
        'peaks',
        'max_seconds',
    ];

    public function __construct(
        public float $probeTimeoutSeconds,
        public int $probeMaxBytes,
        public int $waveformPeaks,
        public int $waveformMaxSeconds,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     */
    public static function fromArray(array $config, string $path = 'chatom-voice-message'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, self::ALLOWED_KEYS, $path);

        $timeoutSeconds = 15.0;
        $maxBytes = 26_214_400;
        if (array_key_exists('probe', $config)) {
            if (! is_array($config['probe'])) {
                $validator->add($path.'.probe', 'must be an array');
            } else {
                $validator->rejectUnknownKeys($config['probe'], self::PROBE_KEYS, $path.'.probe');

                if (array_key_exists('timeout_seconds', $config['probe'])) {
                    $raw = $config['probe']['timeout_seconds'];
                    if ((! is_int($raw) && ! is_float($raw)) || (float) $raw < 0.05 || (float) $raw > 15.0) {
                        $validator->add($path.'.probe.timeout_seconds', 'must be a number between 0.05 and 15.0');
                    } else {
                        $timeoutSeconds = (float) $raw;
                    }
                }

                if (array_key_exists('max_bytes', $config['probe'])) {
                    $raw = $config['probe']['max_bytes'];
                    if (! is_int($raw) || $raw < 1) {
                        $validator->add($path.'.probe.max_bytes', 'must be a positive integer');
                    } else {
                        $maxBytes = $raw;
                    }
                }
            }
        }

        $peaks = 64;
        $maxSeconds = 300;
        if (array_key_exists('waveform', $config)) {
            if (! is_array($config['waveform'])) {
                $validator->add($path.'.waveform', 'must be an array');
            } else {
                $validator->rejectUnknownKeys($config['waveform'], self::WAVEFORM_KEYS, $path.'.waveform');

                if (array_key_exists('peaks', $config['waveform'])) {
                    $raw = $config['waveform']['peaks'];
                    if (! is_int($raw) || $raw < 1 || $raw > 1024) {
                        $validator->add($path.'.waveform.peaks', 'must be an integer between 1 and 1024');
                    } else {
                        $peaks = $raw;
                    }
                }

                if (array_key_exists('max_seconds', $config['waveform'])) {
                    $raw = $config['waveform']['max_seconds'];
                    if (! is_int($raw) || $raw < 1 || $raw > 300) {
                        $validator->add($path.'.waveform.max_seconds', 'must be an integer between 1 and 300');
                    } else {
                        $maxSeconds = $raw;
                    }
                }
            }
        }

        $validator->failIfAny();

        return new self(
            probeTimeoutSeconds: $timeoutSeconds,
            probeMaxBytes: $maxBytes,
            waveformPeaks: $peaks,
            waveformMaxSeconds: $maxSeconds,
        );
    }
}
