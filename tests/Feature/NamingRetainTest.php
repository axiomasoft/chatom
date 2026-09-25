<?php

declare(strict_types=1);

use Chatom\Models\Members\ChannelMember;
use Chatom\Panels\Panel;
use Chatom\Schema\PanelTablesBuilder;

it('keeps the D24 retain spellings loadable', function (): void {
    expect(class_exists(ChannelMember::class))->toBeTrue()
        ->and(class_exists(Panel::class))->toBeTrue()
        ->and(class_exists(PanelTablesBuilder::class))->toBeTrue()
        ->and((new ChannelMember)->getTable())->toBe('chatom_members');
});

it('keeps accepted_by_member_id as the actor column spelling', function (): void {
    $source = file_get_contents(dirname(__DIR__, 2).'/packages/forum/src/Models/Topics/ForumTopic.php');

    expect($source)->toContain('accepted_by_member_id');
});
