<?php

declare(strict_types=1);

use Chatom\Members\Models\ChannelMember;
use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Space;

it('keeps the D24 retain spellings loadable', function (): void {
    expect(class_exists(ChannelMember::class))->toBeTrue()
        ->and(class_exists(Space::class))->toBeTrue()
        ->and(class_exists(SpaceTablesBuilder::class))->toBeTrue()
        ->and((new (config('chatom.models.member')))->getTable())->toBe('chatom_members');
});

it('keeps accepted_by_member_id as the actor column spelling', function (): void {
    $source = file_get_contents(dirname(__DIR__, 2).'/packages/forum/src/Topics/Internal/Models/ForumTopic.php');

    expect($source)->toContain('accepted_by_member_id');
});
