<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Attachments\Configuration\AttachmentsOptions;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\SectionCompiler;
use Chatom\Forum\Configuration\ForumOptions;
use Chatom\Forum\ForumServiceProvider;
use Chatom\VoiceMessage\Configuration\VoiceMessageOptions;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\Configuration\WebhooksOptions;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\WebhooksServiceProvider;
use Packman\Config\Data\CompileContext;

function companionSectionsFixture(array $roots = []): object
{
    $sections = [];
    foreach ([AttachmentsServiceProvider::class, ForumServiceProvider::class, VoiceMessageServiceProvider::class, WebhooksServiceProvider::class] as $provider) {
        foreach ($provider::CONFIG_SECTIONS as $section) {
            $sections[] = new $section;
        }
    }

    return (new SectionCompiler)->compile($sections, $roots, new CompileContext('testing', 'testing', ['testing'], null, false));
}

it('compiles the companion sections with bounded defaults', function (): void {
    $compiled = companionSectionsFixture();
    expect($compiled->settings)->toHaveCount(10)
        ->and($compiled->get(AttachmentSettings::class)->maxSizeFor(null, 'image'))->toBe(26_214_400)
        ->and($compiled->get(WebhookDeliveryPolicy::class)->backoffFor(99))->toBe(300);
});

it('aggregates invalid companion values without clamps or disabled zero limits', function (): void {
    try {
        companionSectionsFixture([
            'chatom-webhooks' => ['timeout' => 20, 'lease_seconds' => 10, 'backoff' => []],
            'chatom-attachments' => ['max_size' => ['default' => 0]],
            'chatom-forum' => ['space' => 'default'],
            'chatom-voice-message' => ['waveform' => ['peaks' => 0, 'max_seconds' => 301]],
        ]);
        test()->fail('Invalid values must not compile.');
    } catch (InvalidConfigurationException $exception) {
        expect(implode("\n", $exception->problems()))->toContain(
            'chatom-webhooks.lease_seconds', 'chatom-webhooks.backoff', 'chatom-attachments.max_size:',
            'chatom-forum.space: must name a dedicated space, not "default"', 'chatom-voice-message.waveform.peaks', 'chatom-voice-message.waveform.max_seconds',
        );
    }
});

it('validates complete attachment override maps before applying an unsafe lift', function (): void {
    $settings = companionSectionsFixture(['chatom-attachments' => ['unsafe_unbounded' => true]])->get(AttachmentSettings::class);
    expect($settings->maxSizeFor(null, 'image'))->toBeNull();
    expect(fn () => $settings->maxSizeFor(['default' => 0], 'image', 'forum'))->toThrow(InvalidConfigurationException::class)
        ->and(fn () => $settings->allowedTypesFor(['unknown'], 'forum'))->toThrow(InvalidConfigurationException::class);
});

it('coerces numeric and boolean environment string overrides across all companion Options classes matching SectionCompiler', function (): void {
    $roots = [
        'chatom-webhooks' => [
            'timeout' => '10',
            'lease_seconds' => '45',
            'max_attempts' => '5',
            'backoff' => ['10', '30', '60'],
            'disable_after_failures' => '12',
            'retention_days' => '30',
            'replay_window_seconds' => '300',
            'rotation_window_seconds' => '86400',
            'max_redirects' => '0',
            'max_body_bytes' => '262144',
        ],
        'chatom-attachments' => [
            'unsafe_unbounded' => '1',
            'max_size' => ['default' => '1048576', 'image' => '524288'],
        ],
        'chatom-forum' => [
            'features' => ['attachments' => 'true', 'pins' => 'false'],
            'moderation' => [
                'default_trust_level' => '50',
                'content_limits' => [
                    'below_trust_level' => '10',
                    'max_links' => '3',
                    'max_mentions' => null,
                ],
            ],
        ],
        'chatom-voice-message' => [
            'probe' => ['timeout_seconds' => '12.5', 'max_bytes' => '2097152'],
            'waveform' => ['peaks' => '64', 'max_seconds' => '180'],
        ],
    ];

    $compiled = companionSectionsFixture($roots);
    $webhooks = WebhooksOptions::fromArray($roots['chatom-webhooks']);
    $attachments = AttachmentsOptions::fromArray($roots['chatom-attachments']);
    $forum = ForumOptions::fromArray($roots['chatom-forum']);
    $voiceMessage = VoiceMessageOptions::fromArray($roots['chatom-voice-message']);

    expect($compiled->get(WebhookDeliveryPolicy::class)->timeout)->toBe(10)
        ->and($webhooks->timeout)->toBe(10)
        ->and($webhooks->leaseSeconds)->toBe(45)
        ->and($webhooks->backoff)->toBe([10, 30, 60])
        ->and($attachments->unsafeUnbounded)->toBeTrue()
        ->and($attachments->maxSize)->toBe(['default' => 1_048_576, 'image' => 524_288])
        ->and($forum->features)->toBe(['attachments' => true, 'pins' => false])
        ->and($forum->defaultTrustLevel)->toBe(50)
        ->and($voiceMessage->probeTimeoutSeconds)->toBe(12.5)
        ->and($voiceMessage->probeMaxBytes)->toBe(2_097_152)
        ->and($voiceMessage->waveformPeaks)->toBe(64)
        ->and($voiceMessage->waveformMaxSeconds)->toBe(180);
});
