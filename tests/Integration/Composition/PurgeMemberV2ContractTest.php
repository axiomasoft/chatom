<?php

declare(strict_types=1);

use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Plugins\Data\PurgeMemberDefinition;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Chatom\Tests\Fixtures\Composition\PurgeMemberV2;
use Chatom\Tests\Fixtures\Composition\PurgeVeto;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../../Fixtures/Composition/PurgeMembersV2.php';
uses(DatabaseMigrations::class);

beforeEach(function (): void {
    FixturePlugins::add(app(), 'Chatom\\Tests\\Fixtures\\Composition', [
        ['purgeMemberDefinition', [new PurgeMemberDefinition('test.purge.one', PurgeMemberV2::class)]],
        ['purgeMemberDefinition', [new PurgeMemberDefinition('test.purge.two', PurgeVeto::class)]],
    ], 'purge-members');
    Schema::create('p25_purge_rows', fn (Blueprint $table) => $table->string('message_id'));
    PurgeMemberV2::$calls = [];
    PurgeMemberV2::$veto = false;
});

it('passes immutable identity to members inside the core purge transaction after every veto', function (): void {
    $message = PortRows::message(PortRows::channel());
    DB::table('p25_purge_rows')->insert(['message_id' => $message->getKey()]);
    app(MessageService::class)->purge($message);
    expect(array_column(PurgeMemberV2::$calls, 0))->toBe(['veto', 'veto-last', 'purge'])
        ->and(PurgeMemberV2::$calls[2][3])->toBeGreaterThan(0)
        ->and(DB::table('p25_purge_rows')->count())->toBe(0);
});

it('keeps message and owner rows when the final member vetoes before cleanup', function (): void {
    $message = PortRows::message(PortRows::channel());
    DB::table('p25_purge_rows')->insert(['message_id' => $message->getKey()]);
    PurgeMemberV2::$veto = true;
    expect(fn () => app(MessageService::class)->purge($message))->toThrow(MessageRejectedException::class);
    expect(array_column(PurgeMemberV2::$calls, 0))->toBe(['veto', 'veto-last'])
        ->and(DB::table('p25_purge_rows')->count())->toBe(1)
        ->and(DB::table('chatom_messages')->where('id', $message->getKey())->exists())->toBeTrue();
});
