<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Attributes\Api;
use Chatom\Operations\Enums\ReceiptCode;

#[Api(since: '1.0')]
final readonly class NodeActionResult
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $viewerState
     */
    public function __construct(
        public string $instanceId,
        public int $version,
        public array $data,
        public ?array $viewerState,
        public ReceiptCode $receipt,
    ) {}
}
