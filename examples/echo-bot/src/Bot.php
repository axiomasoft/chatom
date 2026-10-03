<?php

declare(strict_types=1);

namespace Acme\EchoBot;

use Chatom\Agents\Contracts\Agent;
use Illuminate\Database\Eloquent\Model;

final class Bot extends Model implements Agent
{
    protected $table = 'bots';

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

    public function handlerKey(): string
    {
        return 'echo';
    }
}
