<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Security;

use Chatom\Agents\Contracts\Agent;

final readonly class MatrixAgent implements Agent
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Matrix agent';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }

    public function handlerKey(): string
    {
        return 'matrix';
    }
}
