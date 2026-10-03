<?php

declare(strict_types=1);

namespace Acme\EchoBot\Tests\Support;

use Chatom\Actors\Contracts\Actor;
use Illuminate\Database\Eloquent\Model;

final class User extends Model implements Actor
{
    protected $guarded = [];

    public $timestamps = false;

    public function getChatomId(): string|int
    {
        return (string) $this->getKey();
    }

    public function getChatomName(): string
    {
        return (string) $this->getAttribute('name');
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}
