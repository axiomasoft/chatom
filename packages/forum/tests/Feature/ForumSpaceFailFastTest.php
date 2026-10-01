<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;

it('throws during compilation when the forum names the default space', function (): void {
    ChatomConfig::set('chatom-forum.space', 'default');
    expect(fn () => app(RuntimeDefinitions::class))->toThrow(InvalidConfigurationException::class,
        'chatom-forum.space: must name a dedicated space, not "default"');
});

afterEach(function (): void {
    // The Testbench teardown rolls the schema back from the live definitions, so the forum space must be valid again.
    ChatomConfig::set('chatom-forum.space', 'forum');
});

it('cannot publish a partially compiled registry for invalid forum configuration', function (): void {
    ChatomConfig::set('chatom-forum.space', 'default');
    expect(fn () => app(SpaceDefinitions::class)->all())->toThrow(InvalidConfigurationException::class);
    ChatomConfig::set('chatom-forum.space', 'forum');
    expect(app(SpaceDefinitions::class)->get(SpaceId::from('default'))->getId())->toBe('default');
});

it('builds a valid dedicated space with the configured table names', function (): void {
    ChatomConfig::set('chatom-forum.space', 'renamed_forum');
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('renamed_forum'));
    expect($space->getId())->toBe('renamed_forum')->and($space->table('messages'))->toBe('chatom_renamed_forum_messages');
});
