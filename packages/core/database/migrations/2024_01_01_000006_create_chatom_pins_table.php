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
            ChatomSchema::reference(table: $table, column: 'message_id');
            ChatomSchema::actor(table: $table, column: 'pinned_by');

            $table->timestamp('pinned_at');

            $table->unique(['channel_id', 'message_id']);

            $table->foreign('channel_id')
                ->references('id')
                ->on(config('chatom.table_names.channels'))
                ->cascadeOnDelete();

            $table->foreign('message_id')
                ->references('id')
                ->on(config('chatom.table_names.messages'))
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return config('chatom.table_names.pins');
    }
};
