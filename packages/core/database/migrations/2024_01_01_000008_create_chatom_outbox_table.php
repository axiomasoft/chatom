<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Services\ChatomSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            ChatomSchema::key(table: $table);

            $table->string('event_id')->unique();
            ChatomSchema::space(table: $table);
            $table->string('topic')->nullable();
            $table->string('event');
            $table->json('payload');
            $table->timestamp('available_at');
            $table->timestamp('dispatched_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('status')->default('pending');
            $table->timestamps();

            $table->index(['status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return config('chatom.table_names.outbox');
    }
};
