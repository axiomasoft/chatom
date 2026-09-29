<?php

declare(strict_types=1);

namespace Chatom\Support\Models\Concerns;

use Chatom\Attributes\Spi;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Config-driven primary key for default-space models.
 *
 * Deliberately NOT `use HasUuids` (D13 footgun): a static framework trait would
 * hardcode the key type at class-definition time, breaking the per-space
 * "uuid7 | ulid | bigint" choice that lives in config('chatom.ids.default').
 * Instead this concern reads the strategy at runtime — initialize* configures
 * the key type, boot* fills a fresh key on `creating` when one was not supplied.
 *
 * @mixin Model
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
trait HasChatomKey
{
    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    protected static function chatomSettings(string $class): object
    {
        return Container::getInstance()->make($class);
    }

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
     * Default-space models read the global default; the HasChatomSpace concern
     * overrides this to read the per-space strategy (D13). Kept as a seam so the
     * key behaviour follows the same space that owns getTable().
     */
    protected function chatomIdStrategyKey(): string
    {
        return static::chatomSettings(IdStrategySettings::class)->default;
    }

    /**
     * Route Eloquent reads and writes through the compiled space connection
     * (CH-005). Default-space models follow the `default` space; per-space
     * subclasses declare `$chatomSpace`.
     */
    public function getConnectionName(): ?string
    {
        if (! $this->usesSpaceConnection()) {
            return parent::getConnectionName();
        }

        $spaceId = $this->chatomConnectionSpaceId();

        if (! app()->bound(SpaceRegistry::class)) {
            return parent::getConnectionName();
        }

        $registry = app(SpaceRegistry::class);

        if (! $registry->has($spaceId)) {
            return parent::getConnectionName();
        }

        return $registry->get($spaceId)->connectionName();
    }

    private function usesSpaceConnection(): bool
    {
        if (property_exists($this, 'chatomSpace')) {
            $declared = $this->chatomSpace;

            if (is_string($declared) && $declared !== '') {
                return true;
            }
        }

        return property_exists($this, 'chatomEntity')
            && is_string($this->chatomEntity)
            && $this->chatomEntity !== '';
    }

    private function chatomConnectionSpaceId(): string
    {
        if (property_exists($this, 'chatomSpace')) {
            $declared = $this->chatomSpace;

            if (is_string($declared) && $declared !== '') {
                return $declared;
            }
        }

        $space = $this->attributes['space'] ?? null;

        return is_string($space) && $space !== '' ? $space : 'default';
    }

    /**
     * Related model class for this instance's space, so eager loads and
     * relations stay on the same storage boundary as the parent row.
     *
     * @return class-string
     */
    protected function chatomRelatedModel(string $entity): string
    {
        if ($this->usesSpaceConnection() && app()->bound(SpaceRegistry::class)) {
            $registry = app(SpaceRegistry::class);
            $spaceId = $this->chatomConnectionSpaceId();

            if ($registry->has($spaceId)) {
                return $registry->get($spaceId)->model($entity);
            }
        }

        return static::chatomSettings(StorageSettings::class)->model($entity);
    }
}
