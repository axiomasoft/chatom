<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Http;

use Acme\ChatomBadge\Operations\AwardBadgeCommand;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Operations\Contracts\Operations;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceSelector;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class BadgeController
{
    public function __construct(
        private ActorDirectory $actors, private Authorizer $authorizer, private Messages $messages,
        private SpaceDefinitions $spaces, private DatabaseManager $database, private SpaceSelector $selector,
        private Operations $operations,
    ) {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        $actor = $this->actors->authenticate($request);
        abort_if($actor === null, 401);
        $space = $this->selector->select($request);
        abort_if($space !== null && ! is_string($space), 422);
        $definition = $space === null ? $this->spaces->default() : $this->spaces->get(SpaceId::from($space));
        $message = $this->messages->find(new FindMessage(MessageId::from($id), $definition->spaceId()));
        abort_if($this->authorizer->memberOf($message->channel, $actor, $definition->spaceId()) === null, 403);

        return new JsonResponse(['data' => $this->database->connection($definition->connectionName())
            ->table($definition->table('badge_awards'))->where('message_id', $id)->orderBy('instance_id')->get()->all()]);
    }

    public function award(Request $request, string $id): JsonResponse
    {
        $actor = $this->actors->authenticate($request);
        abort_if($actor === null, 401);
        $selected = $this->selector->select($request);
        abort_if($selected !== null && ! is_string($selected), 422);
        $space = $selected === null || $selected === '' ? $this->spaces->default() : $this->spaces->get(SpaceId::from($selected));
        $input = $request->validate([
            'instance_id' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]+$/D'],
            'title' => ['required', 'string', 'max:80'],
        ]);
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && trim($key) !== '' && strlen($key) <= 128, 422);
        $result = $this->operations->run('acme.badge.award', $space->spaceId(), $actor, new AwardBadgeCommand(
            $id, $input['instance_id'], $input['title'], $key,
        ));

        return new JsonResponse(['data' => ['outcome' => $result->outcome->value]], $result->changed() ? 201 : 200);
    }
}
