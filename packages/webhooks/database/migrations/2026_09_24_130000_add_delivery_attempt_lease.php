<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fence columns for delivery attempts. Published create-migrations stay intact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->deliveries(), function (Blueprint $table): void {
            $table->string('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->string('failure_class')->nullable();
            $table->index(['status', 'lease_expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table($this->deliveries(), function (Blueprint $table): void {
            $table->dropIndex(['status', 'lease_expires_at']);
            $table->dropColumn(['lease_token', 'lease_expires_at', 'failure_class']);
        });
    }

    private function deliveries(): string
    {
        return config('chatom-webhooks.table_names.webhook_deliveries');
    }
};
