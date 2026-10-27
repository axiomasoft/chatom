<?php

declare(strict_types=1);

use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Chatom\Tests\Fixtures\Composition\LegacyPurgeHost;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Chatom\Tests\Fixtures\Composition\PurgeParticipant;
use Chatom\Tests\Fixtures\Composition\PurgeVeto;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../../Fixtures/Composition/PurgeParticipants.php';
uses(DatabaseMigrations::class);

beforeEach(function (): void {
    FixturePlugins::add(app(), 'Chatom\\Tests\\Fixtures\\Composition', [
        ['purgeParticipant', [PurgeParticipant::class]],
        ['purgeMember', [LegacyPurgeHost::class]],
        ['purgeParticipant', [PurgeVeto::class]],
    ], 'purge-participants');
    Schema::create('p25_purge_rows', fn (Blueprint $table) => $table->string('message_id'));
    PurgeParticipant::$calls = [];
    PurgeParticipant::$veto = false;
});

it('passes immutable identity to participants inside the core purge transaction after every veto', function (): void {
    $message = PortRows::message(PortRows::channel());
    DB::table('p25_purge_rows')->insert(['message_id' => $message->getKey()]);
    app(MessageService::class)->purge($message);
    expect(array_column(PurgeParticipant::$calls, 0))->toBe(['veto', 'legacy-veto', 'veto-last', 'purge', 'legacy-purge'])
        ->and(PurgeParticipant::$calls[3][3])->toBeGreaterThan(0)
        ->and(DB::table('p25_purge_rows')->count())->toBe(0);
});

it('keeps message and owner rows when the final participant vetoes before cleanup', function (): void {
    $message = PortRows::message(PortRows::channel());
    DB::table('p25_purge_rows')->insert(['message_id' => $message->getKey()]);
    PurgeParticipant::$veto = true;
    expect(fn () => app(MessageService::class)->purge($message))->toThrow(MessageRejectedException::class);
    expect(array_column(PurgeParticipant::$calls, 0))->toBe(['veto', 'legacy-veto', 'veto-last'])
        ->and(DB::table('p25_purge_rows')->count())->toBe(1)
        ->and(DB::table('chatom_messages')->where('id', $message->getKey())->exists())->toBeTrue();
});
