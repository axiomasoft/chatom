<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Members\Enums\MemberRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function auditChannelActor(string $id, string $name = 'Actor'): Actor
{
    return new class($id, $name) implements Actor
    {
        public function __construct(
            private readonly string $id,
            private readonly string $name,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return $this->name;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

it('audits role change and remove without bodies or secrets', function (): void {
    $this->travelTo(now()->startOfSecond());
    $ownerId = '11111111-1111-7111-8111-111111111111';
    $memberId = '22222222-2222-7222-8222-222222222222';
    $service = app(ChannelService::class);
    $channel = $service->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', $ownerId),
        name: 'Audit channel',
        memberIds: [ActorRef::of('user', $memberId)],
    ));

    $service->updateRole(
        channel: $channel,
        actor: auditChannelActor($memberId),
        role: MemberRole::Moderator,
        expectedRevision: 1,
        caller: auditChannelActor($ownerId),
    );
    // The recorder stores seconds; give the next event a distinct timestamp.
    $this->travel(1)->seconds();
    $service->removeMember(
        channel: $channel,
        actor: auditChannelActor($memberId),
        caller: auditChannelActor($ownerId),
    );

    $rows = DB::table('chatom_audit_records')->orderBy('occurred_at')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->action)->toBe(AuditAction::Role->value)
        ->and($rows[1]->action)->toBe(AuditAction::Remove->value);

    $payload = json_encode($rows->all());

    expect($payload)->not->toContain('Audit channel')
        ->and($payload)->not->toContain('signing_secret')
        ->and($payload)->toContain($memberId);

    $roleTarget = is_string($rows[0]->target)
        ? json_decode($rows[0]->target, true, 512, JSON_THROW_ON_ERROR)
        : (array) $rows[0]->target;

    expect($roleTarget['role'])->toBe('moderator')
        ->and($roleTarget)->not->toHaveKey('body')
        ->and($roleTarget)->not->toHaveKey('note');
});
