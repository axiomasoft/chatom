<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Http;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class BadgeController
{
    public function __construct(
        private ActorDirectory $actors, private Authorizer $authorizer, private Messages $messages,
        private SpaceDefinitions $spaces, private DatabaseManager $database,
    ) {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        $actor = $this->actors->authenticate($request);
        abort_if($actor === null, 401);
        $space = $request->query('space');
        abort_if($space !== null && ! is_string($space), 422);
        $definition = $space === null ? $this->spaces->default() : $this->spaces->get(SpaceId::from($space));
        $message = $this->messages->find(new FindMessage(MessageId::from($id), $definition->spaceId()));
        abort_if($this->authorizer->memberOf($message->channel, $actor, $definition->spaceId()) === null, 403);

        return new JsonResponse(['data' => $this->database->connection($definition->connectionName())
            ->table($definition->table('badge_awards'))->where('message_id', $id)->orderBy('instance_id')->get()->all()]);
    }
}
