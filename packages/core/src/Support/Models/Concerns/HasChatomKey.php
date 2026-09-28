<?php

declare(strict_types=1);

namespace Chatom\Support\Models\Concerns;

use Chatom\Configuration\Config;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Config-driven primary key for default-panel models.
 *
 * Deliberately NOT `use HasUuids` (D13 footgun): a static framework trait would
 * hardcode the key type at class-definition time, breaking the per-panel
 * "uuid7 | ulid | bigint" choice that lives in config('chatom.ids.default').
 * Instead this concern reads the strategy at runtime — initialize* configures
 * the key type, boot* fills a fresh key on `creating` when one was not supplied.
 *
 * @mixin Model
 */
trait HasChatomKey
{
    /**
     * Configure key type for non-integer strategies. Called by Eloquent for
     * every fresh instance (Model::initializeTraits).
     */
    public function initializeHasChatomKey(): void
    {
        if ($this->usesGeneratedStringKey()) {
            $this->setKeyType('string');
            $this->setIncrementing(false);
        }
    }

    /**
     * Register a creating hook that generates the key for string strategies.
     */
    public static function bootHasChatomKey(): void
    {
        static::creating(function (Model $model): void {
            /** @var Model&self $model */
            if (! $model->usesGeneratedStringKey()) {
                return;
            }

            $key = $model->getKeyName();

            if (! empty($model->getAttribute($key))) {
                return;
            }

            $model->setAttribute($key, $model->newChatomKey());
        });
    }

    /**
     * Generate a fresh key value for the configured string strategy.
     */
    protected function newChatomKey(): string
    {
        return match ($this->chatomIdStrategyKey()) {
            'ulid' => (string) Str::ulid(),
            default => (string) Str::uuid7(),
        };
    }

    /**
     * Whether the configured strategy uses an application-generated string key
     * (uuid7/ulid). The bigint strategy keeps Eloquent's auto-increment default.
     */
    protected function usesGeneratedStringKey(): bool
    {
        return in_array($this->chatomIdStrategyKey(), ['uuid7', 'ulid'], strict: true);
    }

    /**
     * The id strategy key (uuid7|ulid|bigint) that governs this model's key.
     *
     * Default-panel models read the global default; the HasChatomPanel concern
     * overrides this to read the per-panel strategy (D13). Kept as a seam so the
     * key behaviour follows the same panel that owns getTable().
     */
    protected function chatomIdStrategyKey(): string
    {
        return Config::idStrategy();
    }

    /**
     * Route Eloquent reads and writes through the compiled panel connection
     * (CH-005). Default-panel models follow the `default` panel; per-panel
     * subclasses declare `$chatomPanel`.
     */
    public function getConnectionName(): ?string
    {
        if (! $this->usesPanelConnection()) {
            return parent::getConnectionName();
        }

        $panelId = $this->chatomConnectionPanelId();

        if (! app()->bound(PanelRegistry::class)) {
            return parent::getConnectionName();
        }

        $registry = app(PanelRegistry::class);

        if (! $registry->has($panelId)) {
            return parent::getConnectionName();
        }

        return $registry->get($panelId)->connectionName();
    }

    private function usesPanelConnection(): bool
    {
        if (property_exists($this, 'chatomPanel')) {
            $declared = $this->chatomPanel;

            if (is_string($declared) && $declared !== '') {
                return true;
            }
        }

        return property_exists($this, 'chatomEntity')
            && is_string($this->chatomEntity)
            && $this->chatomEntity !== '';
    }

    private function chatomConnectionPanelId(): string
    {
        if (property_exists($this, 'chatomPanel')) {
            $declared = $this->chatomPanel;

            if (is_string($declared) && $declared !== '') {
                return $declared;
            }
        }

        $panel = $this->attributes['panel'] ?? null;

        return is_string($panel) && $panel !== '' ? $panel : 'default';
    }

    /**
     * Related model class for this instance's panel, so eager loads and
     * relations stay on the same storage boundary as the parent row.
     *
     * @return class-string
     */
    protected function chatomRelatedModel(string $entity): string
    {
        if ($this->usesPanelConnection() && app()->bound(PanelRegistry::class)) {
            $registry = app(PanelRegistry::class);
            $panelId = $this->chatomConnectionPanelId();

            if ($registry->has($panelId)) {
                return $registry->get($panelId)->model($entity);
            }
        }

        return Config::model($entity);
    }
}
