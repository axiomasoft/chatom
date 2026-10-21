<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\ImageNode;
use Chatom\Attachments\Tests\TestCase;
use Chatom\Documents\Testing\NodeRegistryView;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->in(__DIR__.'/Feature/BootTest.php');

uses(TestCase::class)->in(__DIR__.'/Unit', __DIR__.'/Feature');

/** The built-in nodes plus `chatom.image`, without the container. */
function imageNodeRegistry(): NodeRegistryView
{
    return extensionsFixture([])->with(ImageNode::definition());
}
