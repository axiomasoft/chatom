<?php

declare(strict_types=1);

namespace App\Models;

use Chatom\Actors\Contracts\Chatable;
use Illuminate\Foundation\Auth\User as Authenticatable;

final class User extends Authenticatable implements Chatable
{
    public function getChatomId(): string|int
    {
        return $this->getKey();
    }

    public function getChatomName(): string
    {
        return (string) ($this->name ?? 'User '.$this->getChatomId());
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}
