<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Poll\Data\PollData;
use Throwable;

final class PollCodec implements NodeCodec
{
    public function decode(array $data): MessageNodePayload
    {
        try {
            return PollData::fromArray($data);
        } catch (Throwable $exception) {
            throw new NodePayloadException('hydration_failed', message: $exception->getMessage());
        }
    }

    public function encode(MessageNodePayload $payload): array
    {
        return $payload->toArray();
    }
}
