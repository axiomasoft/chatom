<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forward identity for D21 fan-out. Published create-migrations stay intact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->endpoints(), function (Blueprint $table): void {
            $table->unsignedInteger('revision')->default(1);
            $table->string('space')->default('default');
            $table->string('storage_connection')->nullable();
            $table->boolean('allow_cross_scope')->default(false);
        });

        Schema::table($this->deliveries(), function (Blueprint $table): void {
            $table->string('event_id')->nullable();
            $table->string('destination_revision')->nullable();
            $table->unique(['event_id', 'destination_revision'], 'chatom_delivery_event_destination_unique');
            $table->index('event_id');
        });
    }

    public function down(): void
    {
        Schema::table($this->deliveries(), function (Blueprint $table): void {
            $table->dropUnique('chatom_delivery_event_destination_unique');
            $table->dropIndex(['event_id']);
            $table->dropColumn(['event_id', 'destination_revision']);
        });

        Schema::table($this->endpoints(), function (Blueprint $table): void {
            $table->dropColumn(['revision', 'space', 'storage_connection', 'allow_cross_scope']);
        });
    }

    private function endpoints(): string
    {
        return config('chatom-webhooks.table_names.webhook_endpoints');
    }

    private function deliveries(): string
    {
        return config('chatom-webhooks.table_names.webhook_deliveries');
    }
};
