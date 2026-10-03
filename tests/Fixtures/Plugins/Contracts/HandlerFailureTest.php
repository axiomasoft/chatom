<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Contracts\HandlerContractTestCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/Support.php';

class HandlerFailureTest extends HandlerContractTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, FixtureProvider::class];
    }

    private int $writes = 0;

    protected function prepareAction(): void
    {
        $this->writes = 0;
    }

    protected function effects(): array
    {
        return ['writes' => $this->writes];
    }

    protected function performAction(string $key, bool $authorized): TestResponse
    {
        $this->writes++;

        return TestResponse::fromBaseResponse(new JsonResponse(['ok' => true], $authorized ? 200 : 403));
    }
}
