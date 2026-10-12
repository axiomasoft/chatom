<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\OpenApiResponse;
use Illuminate\Http\Request;

/** Actor provider and OpenAPI document shared by the route conformance tests. */
function conformanceSetUp(): void
{
    OpenApiResponse::useDocument(dirname(__DIR__, 2).'/docs/reference/contracts/openapi.json');
    $provider = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return is_string($id) && $id !== '' ? new TestActor($id) : null;
        }

        public function resolveById(string|int $id): ?Actor
        {
            return new TestActor((string) $id);
        }
    };
    ChatomConfig::set('chatom.actors.providers', [$provider::class]);
    app()->instance($provider::class, $provider);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
}
