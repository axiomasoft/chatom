<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Documents\Contracts\ExtensionHandler;
use Illuminate\Database\Eloquent\Model;

final class FakePollHandler implements ExtensionHandler
{
    /**
     * @return array<string, mixed>
     */
    public function handle(string $actionId, mixed $value, Model $instance, Chatable $actor): array
    {
        return [];
    }
}

final class FakePollExtension extends Model
{
    protected $guarded = [];
}

final class NotAnExtensionContract
{
    public string $marker = 'wrong-type';
}
