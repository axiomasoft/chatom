<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Http\Controllers;

use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Models\Channel;
use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Http\Internal\Contract\HttpError;
use Chatom\Http\Internal\Controllers\Controller;
use Chatom\Messages\Internal\Data\RecoveryRequest;
use Chatom\Messages\Internal\Services\RecoveryService;
use Chatom\Operations\Pipeline\OperationSnapshot;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;

/** Exposes the transport-neutral, membership-checked replacement snapshot. */
final class RecoveryController extends Controller
{
    public function __construct(
        private readonly RecoveryService $recovery,
        private readonly SpaceRegistry $spaces,
    ) {}

    public function show(Request $request, string $channel): JsonResponse
    {
        $spaceId = $this->space($request) ?? 'default';
        $checkpoint = $request->input('checkpoint');

        if ($checkpoint !== null && ! is_string($checkpoint)) {
            HttpError::validation(['checkpoint' => ['The checkpoint must be a string.']]);
        }

        $snapshot = $this->recovery->snapshot(
            new OperationSnapshot(
                operationId: 'recovery.snapshot',
                spaceId: $spaceId,
                connection: $this->spaces->get($spaceId)->connectionName(),
                actor: $this->actor($request),
                channelId: $channel,
            ),
            new RecoveryRequest(
                channelId: $channel,
                messageLimit: $this->paginationLimit($request) ?? 50,
                presentedCheckpoint: $checkpoint,
            ),
        );

        // Recovery answers a missing channel with a 200 `clear`, reason not_found: one the caller may not view answers
        // the same, so the reason is no existence oracle. A visible channel without a seat keeps not_member.
        if ($snapshot['reason'] === 'not_member' && ! $this->viewable($request, $channel)) {
            $snapshot['reason'] = 'not_found';
        }

        $messages = $snapshot['messages'];
        $oldest = is_array($messages) ? end($messages) : false;
        $snapshot['history_cursor'] = $snapshot['history_continuation'] !== null && is_array($oldest)
            ? HistoryCursor::wrap(
                'messages:'.$spaceId.':'.$channel,
                new Cursor(['position' => $oldest['position'], 'id' => $oldest['id']], true)->encode(),
            )
            : null;

        return response()->json($snapshot);
    }

    private function viewable(Request $request, string $id): bool
    {
        $channel = resolve(ChannelLookup::class)->find(id: $id, space: $this->space($request));

        return $channel instanceof Channel && $this->mayView($request, $channel);
    }
}
