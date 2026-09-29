<?php

declare(strict_types=1);

use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Configuration\Internal\Services\CompileJournal;
use Chatom\Configuration\Internal\Services\JournalingConfigReader;
use Chatom\Documents\Data\ExtensionTypeDefinition;

function definitionReader(array $values, CompileJournal $journal): JournalingConfigReader
{
    return new JournalingConfigReader('definition', $values, $journal,
        new CompileContext('testing', 'sqlite', ['sqlite'], null, false));
}

it('reads a role to action-list map without losing grants', function (): void {
    $journal = new CompileJournal;
    $type = ChannelTypeDefinition::fromReader(definitionReader(['grants' => ['member' => ['send_message'], 'owner' => []]], $journal));
    expect($type->grants)->toBe(['member' => ['send_message'], 'owner' => []])
        ->and($journal->problems())->toBe([]);
});

it('aggregates invalid roles, action names and action-list shapes', function (): void {
    $journal = new CompileJournal;
    ChannelTypeDefinition::fromReader(definitionReader(['grants' => ['ghost' => [], 'member' => ['ghost_action'], 'owner' => 'send_message']], $journal));
    expect($journal->problems())->toHaveCount(3)
        ->and(implode('\n', $journal->problems()))->toContain('grants.ghost', 'grants.member', 'grants.owner');
});

it('collects definition field and cross-field errors before constructing a safe placeholder', function (): void {
    $journal = new CompileJournal;
    ExtensionTypeDefinition::fromReader(definitionReader(['slug' => '', 'version' => 0, 'interactive' => true, 'storage' => 'child_table'], $journal));
    expect(implode('\n', $journal->problems()))->toContain('slug', 'version', 'handler', 'model');
});
