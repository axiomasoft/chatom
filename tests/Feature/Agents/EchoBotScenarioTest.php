<?php

declare(strict_types=1);

namespace Chatom\Tests\Feature\Agents;

use Acme\EchoBot\Tests\Support\EchoFixture;
use Chatom\Testkit\Scenarios\AgentScenario;

pest()->group('database-free');

final class EchoBotScenarioTest extends AgentScenario
{
    use EchoFixture;
}
