<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audience, secret rotation, and egress flags. Published create-migrations stay intact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->endpoints(), function (Blueprint $table): void {
            $table->text('signing_secret')->change();
            $table->json('data_allowlist')->nullable();
            $table->text('previous_signing_secret')->nullable();
            $table->unsignedInteger('secret_version')->default(1);
            $table->unsignedInteger('previous_secret_version')->nullable();
            $table->timestamp('previous_secret_expires_at')->nullable();
            $table->string('delivery_scope')->default('storage');
            $table->json('scope_allowlist')->nullable();
            $table->boolean('allow_private_network')->default(false);
            $table->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table($this->endpoints(), function (Blueprint $table): void {
            $table->dropColumn([
                'data_allowlist',
                'previous_signing_secret',
                'secret_version',
                'previous_secret_version',
                'previous_secret_expires_at',
                'delivery_scope',
                'scope_allowlist',
                'allow_private_network',
                'revoked_at',
            ]);
        });
    }

    private function endpoints(): string
    {
        return config('chatom-webhooks.table_names.webhook_endpoints');
    }
};
