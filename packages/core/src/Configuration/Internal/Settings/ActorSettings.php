<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Chatom\Actors\Contracts\ActorProvider;
use Illuminate\Database\Eloquent\Model;

final readonly class ActorSettings
{
    /**
     * @param  class-string<Model>  $userModel
     * @param  list<class-string<ActorProvider>>  $providers
     */
    public function __construct(
        public array $providers,
        public string $userModel,
        public string $defaultType,
    ) {}

}
