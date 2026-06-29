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
            ChatomSchema::reference(table: $table, column: 'channel_id');
            ChatomSchema::actor(table: $table, column: 'user_id');

            $table->string('channel_role');
            $table->timestamp('joined_at');
            $table->timestamp('left_at')->nullable();
            $table->timestamp('muted_until')->nullable();
            ChatomSchema::reference(table: $table, column: 'last_read_message_id', nullable: true);
            $table->timestamp('last_read_at')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->boolean('notifications')->default(true);
            $table->timestamps();

            $table->unique(['channel_id', 'user_id']);
            $table->index(['user_id', 'left_at']);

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
        return config('chatom.table_names.members');
    }
};
