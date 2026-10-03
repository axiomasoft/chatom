<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/core/tests/Support/ConfigurationFixtures.php';

use Chatom\Attachments\Internal\ImageNode;
use Chatom\Attachments\Tests\TestCase;
use Chatom\Documents\Internal\NodeRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->in('Feature/BootTest.php');

uses(TestCase::class)->in('Unit', 'Feature');

/** The built-in nodes plus `chatom.image`, without the container. */
function imageNodeRegistry(): NodeRegistry
{
    return extensionsFixture([])->with(ImageNode::definition());
}
