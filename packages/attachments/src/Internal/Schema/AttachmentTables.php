<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Schema;

use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Space;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

final class AttachmentTables
{
    public function create(Space $space): void
    {
        $ids = app(IdStrategyResolver::class)->resolve($space->idStrategyKey());
        DB::connection($space->connectionName())->getSchemaBuilder()->create($space->table('attachments'), function (Blueprint $table) use ($space, $ids): void {
            $this->defineAttachments(table: $table, space: $space, ids: $ids);
        });
    }

    private function defineAttachments(Blueprint $table, Space $space, IdStrategy $ids): void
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
            ->on($space->table('messages'))
            ->cascadeOnDelete();
    }
}
