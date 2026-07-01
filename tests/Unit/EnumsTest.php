<?php

declare(strict_types=1);

use Chatom\Enums\Attachments\AttachmentType;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\DeleteScope;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Enums\Webhooks\WebhookEvent;

it('backs every MemberRole case with its wire value', function (): void {
    expect(MemberRole::Owner->value)->toBe('owner')
        ->and(MemberRole::Moderator->value)->toBe('moderator')
        ->and(MemberRole::Member->value)->toBe('member')
        ->and(MemberRole::Guest->value)->toBe('guest');
});

it('marks Owner and Moderator as privileged', function (MemberRole $role): void {
    expect($role->isPrivileged())->toBeTrue();
})->with([
    'owner' => MemberRole::Owner,
    'moderator' => MemberRole::Moderator,
]);

it('marks Member and Guest as not privileged', function (MemberRole $role): void {
    expect($role->isPrivileged())->toBeFalse();
})->with([
    'member' => MemberRole::Member,
    'guest' => MemberRole::Guest,
]);

it('backs every DeleteScope case with its wire value', function (): void {
    expect(DeleteScope::SelfOnly->value)->toBe('self')
        ->and(DeleteScope::Everyone->value)->toBe('everyone');
});

it('backs every WebhookEvent case with its dotted wire name', function (): void {
    expect(WebhookEvent::MessageCreated->value)->toBe('message.created')
        ->and(WebhookEvent::MessageUpdated->value)->toBe('message.updated')
        ->and(WebhookEvent::MessageDeleted->value)->toBe('message.deleted')
        ->and(WebhookEvent::ChannelCreated->value)->toBe('channel.created')
        ->and(WebhookEvent::ChannelUpdated->value)->toBe('channel.updated')
        ->and(WebhookEvent::MemberAdded->value)->toBe('member.added')
        ->and(WebhookEvent::MemberRemoved->value)->toBe('member.removed')
        ->and(WebhookEvent::ReactionAdded->value)->toBe('reaction.added')
        ->and(WebhookEvent::MessageRead->value)->toBe('message.read');
});

it('backs every MessageType case with its wire value', function (): void {
    expect(MessageType::Regular->value)->toBe('regular')
        ->and(MessageType::System->value)->toBe('system')
        ->and(MessageType::Ephemeral->value)->toBe('ephemeral')
        ->and(MessageType::Error->value)->toBe('error')
        ->and(MessageType::Deleted->value)->toBe('deleted');
});

it('backs every MessageStatus case with its wire value', function (): void {
    expect(MessageStatus::Sending->value)->toBe('sending')
        ->and(MessageStatus::Sent->value)->toBe('sent')
        ->and(MessageStatus::Delivered->value)->toBe('delivered')
        ->and(MessageStatus::Read->value)->toBe('read');
});

it('backs every AttachmentType case with its wire value', function (): void {
    expect(AttachmentType::Image->value)->toBe('image')
        ->and(AttachmentType::Document->value)->toBe('document')
        ->and(AttachmentType::Voice->value)->toBe('voice')
        ->and(AttachmentType::Video->value)->toBe('video');
});
