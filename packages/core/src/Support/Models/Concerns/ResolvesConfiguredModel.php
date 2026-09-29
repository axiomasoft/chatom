<?php

declare(strict_types=1);

namespace Chatom\Support\Models\Concerns;

use Chatom\Attributes\Spi;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Static Eloquent entry points on an abstract base resolve the configured
 * concrete model. A concrete subclass keeps ordinary `new static` behaviour.
 *
 * @mixin Model
 *
 * @phpstan-require-extends Model
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
trait ResolvesConfiguredModel
{
    /**
     * @return class-string
     */
    abstract protected static function configuredModelClass(): string;

    public static function query()
    {
        $class = static::concreteModelClass();

        return $class === static::class ? parent::query() : $class::query();
    }

    public static function on($connection = null)
    {
        $class = static::concreteModelClass();

        return $class === static::class ? parent::on($connection) : $class::on($connection);
    }

    /**
     * @param  Collection<array-key, mixed>|array<array-key, mixed>|int|string  $ids
     * @return int
     */
    public static function destroy($ids)
    {
        $class = static::concreteModelClass();
        $arguments = func_get_args();

        return $class === static::class ? parent::destroy(...$arguments) : $class::destroy(...$arguments);
    }

    /**
     * @param  array<int, mixed>  $parameters
     */
    public static function __callStatic($method, $parameters)
    {
        $class = static::concreteModelClass();

        return $class === static::class
            ? parent::__callStatic($method, $parameters)
            : $class::$method(...$parameters);
    }

    /**
     * @return class-string
     */
    protected static function concreteModelClass(): string
    {
        if (static::class !== self::class) {
            return static::class;
        }

        $class = static::configuredModelClass();

        if (! is_a($class, static::class, true) || $class === static::class) {
            throw new LogicException(static::class.' is abstract; configure a concrete subclass.');
        }

        return $class;
    }
}
