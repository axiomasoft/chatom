<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Http\Controllers;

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
}
