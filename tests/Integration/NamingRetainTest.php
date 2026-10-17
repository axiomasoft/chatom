<?php

declare(strict_types=1);

use Chatom\Configuration\Data\StorageSettings;
use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Space;
use Chatom\Testkit\SchemaFixtures;

it('keeps the retained glossary spellings loadable', function (): void {
    expect(class_exists(ChannelMember::class))->toBeTrue()
        ->and(class_exists(Space::class))->toBeTrue()
        ->and(class_exists(SchemaFixtures::class))->toBeTrue()
        ->and((new (app(StorageSettings::class)->model('member')))->getTable())->toBe('chatom_members');
});

it('keeps accepted_by_member_id as the actor column spelling', function (): void {
    $source = file_get_contents(dirname(__DIR__, 2).'/packages/core/modules/forum/src/Topics/Internal/Models/ForumTopic.php');

    expect($source)->toContain('accepted_by_member_id');
});
