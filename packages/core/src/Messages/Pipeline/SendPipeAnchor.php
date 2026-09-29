<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline;

use Chatom\Attributes\Spi;
use Chatom\Messages\Internal\Pipeline\AuthorizeSender;
use Chatom\Messages\Internal\Pipeline\PersistMentions;

/**
 * Stable names for send-pipeline stages companions insert around.
 * The values match the configured pipeline.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class SendPipeAnchor
{
    public const string AUTHORIZE_SENDER = AuthorizeSender::class;

    public const string PERSIST_MENTIONS = PersistMentions::class;
}
