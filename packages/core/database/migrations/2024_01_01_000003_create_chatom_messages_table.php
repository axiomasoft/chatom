<?php

declare(strict_types=1);

use Chatom\Schema\ChatomSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            ChatomSchema::key(table: $table);
            ChatomSchema::panel(table: $table);
            ChatomSchema::reference(table: $table, column: 'channel_id');
            ChatomSchema::actor(table: $table, column: 'sender_id');

            $table->string('type');
            $table->text('body')->nullable();
            $table->string('status');
            $table->boolean('silent')->default(false);
            ChatomSchema::reference(table: $table, column: 'reply_to_id', nullable: true);
            ChatomSchema::reference(table: $table, column: 'parent_id', nullable: true);
            ChatomSchema::reference(table: $table, column: 'thread_root_id', nullable: true);
            $table->unsignedInteger('reply_count')->default(0);
            ChatomSchema::reference(table: $table, column: 'quoted_message_id', nullable: true);
            $table->string('client_message_id')->nullable();
            $table->json('reaction_summary')->nullable();
            ChatomSchema::extraData(table: $table);
            $table->timestamp('edited_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['channel_id', 'created_at']);
            $table->unique(['channel_id', 'client_message_id']);

            $table->foreign('channel_id')
                ->references('id')
                ->on(config('chatom.table_names.channels'))
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return config('chatom.table_names.messages');
    }
};
