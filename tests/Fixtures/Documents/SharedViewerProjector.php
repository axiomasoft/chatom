<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Documents;

use Chatom\Documents\Contracts\ExtensionHandlerV2;
use Chatom\Documents\Contracts\ProvidesViewerProjection;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use LogicException;

final class SharedViewerProjector implements ExtensionHandlerV2, ProvidesViewerProjection
{
    public static int $calls = 0;

    public function handle(NodeActionContext $context): ExtensionActionResult
    {
        throw new LogicException('The page projector fixture does not execute actions.');
    }

    public function projectAction(NodeActionReadContext $context): NodeActionProjection
    {
        return new NodeActionProjection([], [], null);
    }

    public function projectForViewer(string $viewerId, array $instances): array
    {
        self::$calls++;
        $result = [];
        foreach ($instances as $pair) {
            $result[$pair['messageId']][$pair['instanceId']] = ['viewer' => $viewerId];
        }

        return $result;
    }
}
