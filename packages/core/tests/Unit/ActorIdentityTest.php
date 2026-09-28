<?php

declare(strict_types=1);

use Chatom\Actors\ActorIdentity;
use Chatom\Actors\Contracts\Chatable;

function identityActor(): Chatable
{
    return new class implements Chatable
    {
        public function getChatomId(): string
        {
            return 'actor-1';
        }

        public function getChatomName(): string
        {
            return 'Actor';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

it('encodes anonymous actor namespaces without a database-incompatible NUL byte', function (): void {
    $first = ActorIdentity::from(identityActor());
    $second = ActorIdentity::from(identityActor());

    expect($first->namespace)->not->toContain("\0")
        ->and($first->namespace)->toBe($second->namespace)
        ->and($first->namespace)->toContain('\\0');
});
