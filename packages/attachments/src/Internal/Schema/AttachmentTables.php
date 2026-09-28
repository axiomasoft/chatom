<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Schema;

use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelTransaction;
use Illuminate\Database\Schema\Blueprint;

final class AttachmentTables
{
    public function create(Panel $panel): void
    {
        $ids = app(IdStrategyResolver::class)->resolve($panel->idStrategyKey());
        PanelTransaction::schema($panel)->create($panel->table('attachments'), function (Blueprint $table) use ($panel, $ids): void {
            $this->defineAttachments(table: $table, panel: $panel, ids: $ids);
        });
    }

    private function defineAttachments(Blueprint $table, Panel $panel, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'message_id', nullable: true);

        $table->string('type');
        $table->string('url');
        $table->unsignedInteger('size_bytes');
        $table->string('name')->nullable();
        $table->json('meta')->nullable();
        $table->string('state')->default('finalized');
        $table->string('storage_key')->nullable();
        $table->string('storage_driver')->nullable();
        $table->string('channel_id')->nullable();
        $table->string('actor_namespace')->nullable();
        $table->string('actor_id')->nullable();
        $table->timestamps();

        $table->foreign('message_id')
            ->references('id')
            ->on($panel->table('messages'))
            ->cascadeOnDelete();
    }
}
