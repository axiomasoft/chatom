<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Application-connection A24 trail (D25 E-AUDIT). Not a per-space table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatom_audit_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('action');
            $table->string('actor_namespace');
            $table->string('actor_id');
            $table->json('target');
            $table->string('outcome');
            $table->string('correlation_id')->nullable();
            $table->timestamp('occurred_at');
            $table->index(['action', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatom_audit_records');
    }
};
