<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal;

use Chatom\Attachments\Data\ImageData;
use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Exceptions\NodePayloadException;
use Packman\Attributes\Internal;
use Throwable;

/** Codec of the `chatom.image` node. */
#[Internal]
final class ImageCodec implements NodeCodec
{
    public function decode(array $data): MessageNodePayload
    {
        try {
            return ImageData::fromArray($data);
        } catch (Throwable $exception) {
            throw new NodePayloadException('hydration_failed', message: $exception->getMessage());
        }
    }

    public function encode(MessageNodePayload $payload): array
    {
        return $payload->toArray();
    }
}
