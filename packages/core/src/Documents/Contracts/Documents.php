<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Chatom\Attributes\Api;
use Chatom\Documents\Data\ActOnNode;
use Chatom\Documents\Data\NodeActionResult;

#[Api(since: '1.0')]
interface Documents
{
    public function act(ActOnNode $command): NodeActionResult;
}
