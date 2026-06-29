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

            $table->string('type')->index();
            $table->string('name')->nullable();
            $table->text('description')->nullable();
            $table->string('avatar_url')->nullable();
            ChatomSchema::actor(table: $table, column: 'created_by');
            $table->json('settings')->nullable();
            ChatomSchema::extraData(table: $table);
            $table->boolean('frozen')->default(false);
            ChatomSchema::reference(table: $table, column: 'last_message_id', nullable: true);
            $table->timestamp('last_message_at')->nullable()->index();
            $table->unsignedInteger('member_count')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['panel', 'type']);
            $table->index(['panel', 'last_message_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return config('chatom.table_names.channels');
    }
};
