<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\SectionCompiler;
use Chatom\Forum\ForumServiceProvider;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\WebhooksServiceProvider;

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

it('compiles the eight companion sections with bounded defaults', function (): void {
    $compiled = companionSectionsFixture();
    expect($compiled->settings)->toHaveCount(8)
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
