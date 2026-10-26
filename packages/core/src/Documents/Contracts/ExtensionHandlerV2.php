<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ExtensionHandlerV2
{
    public function handle(NodeActionContext $context): ExtensionActionResult;

    public function projectAction(NodeActionReadContext $context): NodeActionProjection;
}
