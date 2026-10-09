<?php

declare(strict_types=1);

namespace Acme\EchoBot\Tests\Support;

use Acme\EchoBot\Bot;
use Acme\EchoBot\BotActorProvider;
use Acme\EchoBot\EchoBotServiceProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\ChatomServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

trait EchoFixture
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, EchoBotServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.table_names.bots', 'bots');
        $app['config']->set('chatom.actors.providers', [BotActorProvider::class, UserActorProvider::class]);
    }

    /** @return array{ActorRef, ActorRef, ActorRef} */
    protected function createActors(): array
    {
        // Real databases already hold the skeleton `users` table; the in-memory default does not.
        Schema::dropIfExists('users');
        Schema::create('users', static function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name');
        });
        // On a real database the table outlives the test (MySQL commits DDL): drop it for the next suite.
        $this->beforeApplicationDestroyed(static fn () => Schema::dropIfExists('users'));
        User::query()->create(['id' => 1, 'name' => 'Human']);
        Bot::query()->create(['id' => 1, 'name' => 'Echo one']);
        Bot::query()->create(['id' => 2, 'name' => 'Echo two']);

        return [ActorRef::of('user', '1'), ActorRef::of('bot', '1'), ActorRef::of('bot', '2')];
    }
}
