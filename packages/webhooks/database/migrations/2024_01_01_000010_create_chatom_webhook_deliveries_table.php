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
            ChatomSchema::reference(table: $table, column: 'endpoint_id');

            $table->string('event');
            $table->json('payload');
            $table->string('status');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_retry_at']);

            $table->foreign('endpoint_id')
                ->references('id')
                ->on(config('chatom-webhooks.table_names.webhook_endpoints'))
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return config('chatom-webhooks.table_names.webhook_deliveries');
    }
};
