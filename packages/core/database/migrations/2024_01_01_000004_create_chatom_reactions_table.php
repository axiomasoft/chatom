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
            ChatomSchema::reference(table: $table, column: 'message_id');
            ChatomSchema::actor(table: $table, column: 'user_id');

            $table->string('emoji');
            $table->timestamp('created_at')->nullable();

            $table->unique(['message_id', 'user_id', 'emoji']);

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
        return config('chatom.table_names.reactions');
    }
};
