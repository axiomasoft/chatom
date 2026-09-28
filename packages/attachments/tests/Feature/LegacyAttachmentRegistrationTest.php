<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Pipeline\PersistAttachments;
use Chatom\Attachments\Internal\Pipeline\ValidateAttachments;
use Chatom\Messages\Exceptions\InvalidPipelineException;
use Chatom\Messages\Pipeline\ApplyContentFilters;
use Chatom\Messages\Pipeline\AuthorizeSender;
use Chatom\Messages\Pipeline\BroadcastMessage;
use Chatom\Messages\Pipeline\EnforceRateLimit;
use Chatom\Messages\Pipeline\NormalizeContent;
use Chatom\Messages\Pipeline\NotifyOfflineMembers;
use Chatom\Messages\Pipeline\ParseMentions;
use Chatom\Messages\Pipeline\PersistExtensionNodeState;
use Chatom\Messages\Pipeline\PersistMentions;
use Chatom\Messages\Pipeline\PersistMessage;
use Chatom\Messages\Pipeline\RecordOutboxEvent;
use Chatom\Messages\Pipeline\ValidateContent;
use Chatom\Plugins\LegacyRegistration;

it('keeps the send pipeline order when attachments are installed', function (): void {
    expect(config('chatom.pipeline.send_message'))->toBe([
        ValidateContent::class, NormalizeContent::class, ParseMentions::class, AuthorizeSender::class,
        ValidateAttachments::class, ApplyContentFilters::class, EnforceRateLimit::class, PersistMessage::class,
        PersistMentions::class, PersistAttachments::class, PersistExtensionNodeState::class, BroadcastMessage::class,
        RecordOutboxEvent::class, NotifyOfflineMembers::class,
    ]);
    LegacyRegistration::insertSendPipe(app(), ValidateAttachments::class, after: AuthorizeSender::class);
    expect(array_count_values(config('chatom.pipeline.send_message'))[ValidateAttachments::class])->toBe(1);
});

it('rejects a missing anchor instead of appending a send pipe', function (): void {
    $before = config('chatom.pipeline.send_message');

    try {
        LegacyRegistration::insertSendPipe(app(), 'MissingPipe', after: 'MissingAnchor');
        test()->fail('missing anchor must reject');
    } catch (InvalidPipelineException) {
        expect(config('chatom.pipeline.send_message'))->toBe($before);
    }
});
