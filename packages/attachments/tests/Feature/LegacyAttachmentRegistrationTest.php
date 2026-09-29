<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Pipeline\PersistAttachments;
use Chatom\Attachments\Internal\Pipeline\ValidateAttachments;
use Chatom\Messages\Internal\Pipeline\ApplyContentFilters;
use Chatom\Messages\Internal\Pipeline\AuthorizeSender;
use Chatom\Messages\Internal\Pipeline\BroadcastMessage;
use Chatom\Messages\Internal\Pipeline\EnforceRateLimit;
use Chatom\Messages\Internal\Pipeline\NormalizeContent;
use Chatom\Messages\Internal\Pipeline\NotifyOfflineMembers;
use Chatom\Messages\Internal\Pipeline\ParseMentions;
use Chatom\Messages\Internal\Pipeline\PersistExtensionNodeState;
use Chatom\Messages\Internal\Pipeline\PersistMentions;
use Chatom\Messages\Internal\Pipeline\PersistMessage;
use Chatom\Messages\Internal\Pipeline\RecordOutboxEvent;
use Chatom\Messages\Internal\Pipeline\ValidateContent;
use Chatom\Operations\Exceptions\InvalidPipelineException;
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
