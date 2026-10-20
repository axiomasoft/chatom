<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Exceptions;

use Chatom\Attributes\Api;
use RuntimeException;

#[Api(since: '1.0')]
final class UnknownWebhookEndpointException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('webhook_endpoint_unknown');
    }
}
