<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Schema;

use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelTransaction;
use Illuminate\Database\Schema\Blueprint;

final class WebhookTables
{
    public function create(Panel $panel): void
    {
        $schema = PanelTransaction::schema($panel);
        $ids = app(IdStrategyResolver::class)->resolve($panel->idStrategyKey());

        if (! $schema->hasTable($panel->table('webhook_endpoints'))) {
            $schema->create($panel->table('webhook_endpoints'), function (Blueprint $table) use ($ids): void {
                $ids->key(table: $table);
                $table->string('url');
                $table->json('events');
                $table->json('data_allowlist')->nullable();
                $table->text('signing_secret');
                $table->text('previous_signing_secret')->nullable();
                $table->unsignedInteger('secret_version')->default(1);
                $table->unsignedInteger('previous_secret_version')->nullable();
                $table->timestamp('previous_secret_expires_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('revision')->default(1);
                $this->panelDiscriminator(table: $table);
                $table->string('storage_connection')->nullable();
                $table->string('delivery_scope')->default('storage');
                $table->json('scope_allowlist')->nullable();
                $table->boolean('allow_cross_scope')->default(false);
                $table->boolean('allow_private_network')->default(false);
                $table->timestamp('revoked_at')->nullable();
                $table->timestamp('last_triggered_at')->nullable();
                $table->unsignedInteger('failure_count')->default(0);
                $table->timestamps();
            });
        }

        if (! $schema->hasTable($panel->table('webhook_deliveries'))) {
            $schema->create($panel->table('webhook_deliveries'), function (Blueprint $table) use ($panel, $ids): void {
                $ids->key(table: $table);
                $ids->reference(table: $table, column: 'endpoint_id');
                $table->string('event_id')->nullable();
                $table->string('destination_revision')->nullable();
                $table->string('event');
                $table->json('payload');
                $table->string('status');
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamp('next_retry_at')->nullable();
                $table->text('last_error')->nullable();
                $table->string('lease_token')->nullable();
                $table->timestamp('lease_expires_at')->nullable();
                $table->string('failure_class')->nullable();
                $table->timestamps();
                $table->unique(
                    ['event_id', 'destination_revision'],
                    $panel->table('webhook_deliveries').'_event_destination_unique',
                );
                $table->foreign('endpoint_id')
                    ->references('id')
                    ->on($panel->table('webhook_endpoints'))
                    ->cascadeOnDelete();
            });
        }
    }

    private function panelDiscriminator(Blueprint $table): void
    {
        $table->string(column: 'panel')->default(value: 'default')->index();
    }
}
