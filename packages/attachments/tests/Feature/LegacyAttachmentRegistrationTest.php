<?php

declare(strict_types=1);

use Chatom\Attachments\Pipeline\PersistAttachments;
use Chatom\Attachments\Pipeline\ValidateAttachments;
use Chatom\Exceptions\Pipeline\InvalidPipelineException;
use Chatom\Pipeline\Pipes\ApplyContentFilters;
use Chatom\Pipeline\Pipes\AttachExtensions;
use Chatom\Pipeline\Pipes\AuthorizeSender;
use Chatom\Pipeline\Pipes\BroadcastMessage;
use Chatom\Pipeline\Pipes\EnforceRateLimit;
use Chatom\Pipeline\Pipes\NormalizeContent;
use Chatom\Pipeline\Pipes\NotifyOfflineMembers;
use Chatom\Pipeline\Pipes\ParseMentions;
use Chatom\Pipeline\Pipes\PersistMentions;
use Chatom\Pipeline\Pipes\PersistMessage;
use Chatom\Pipeline\Pipes\RecordOutboxEvent;
use Chatom\Pipeline\Pipes\ValidateContent;
use Chatom\Plugins\LegacyRegistration;

it('keeps the send pipeline order when attachments are installed', function (): void {
    expect(config('chatom.pipeline.send_message'))->toBe([
        ValidateContent::class, NormalizeContent::class, ParseMentions::class, AuthorizeSender::class,
        ValidateAttachments::class, ApplyContentFilters::class, EnforceRateLimit::class, PersistMessage::class,
        PersistMentions::class, PersistAttachments::class, AttachExtensions::class, BroadcastMessage::class,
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
