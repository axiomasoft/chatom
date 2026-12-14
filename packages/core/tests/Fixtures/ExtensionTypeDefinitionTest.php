<?php

declare(strict_types=1);

use Chatom\Documents\Contracts\ExtensionHandlerV2;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Illuminate\Database\Eloquent\Model;

final class FakePollHandler implements ExtensionHandlerV2
{
    public function handle(NodeActionContext $context): ExtensionActionResult
    {
        return new ExtensionActionResult(false, [], [], null);
    }

    public function projectAction(NodeActionReadContext $context): NodeActionProjection
    {
        return new NodeActionProjection([], [], null);
    }
}

final class FakePollExtension extends Model
{
    protected $guarded = [];
}

final class NotAnExtensionContract
{
    public string $marker = 'wrong-type';
}
