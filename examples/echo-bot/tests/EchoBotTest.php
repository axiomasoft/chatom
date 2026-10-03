<?php

declare(strict_types=1);

namespace Acme\EchoBot\Tests;

use Acme\EchoBot\Tests\Support\EchoFixture;
use Chatom\Testkit\Scenarios\AgentScenario;

final class EchoBotTest extends AgentScenario
{
    use EchoFixture;
}
