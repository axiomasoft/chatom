<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Contracts\OperationContractTestCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/Support.php';

class OperationFailureTest extends OperationContractTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, FixtureProvider::class];
    }

    private int $writes = 0;

    protected function prepareOperation(): void
    {
        $this->writes = 0;
    }

    protected function effects(): array
    {
        return ['writes' => $this->writes];
    }

    protected function performUnauthorizedOperation(): TestResponse
    {
        $this->writes++;

        return TestResponse::fromBaseResponse(new JsonResponse([], 403));
    }
}
