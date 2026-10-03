<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Contracts\ProjectionContractTestCase;

require_once __DIR__.'/Support.php';

class ProjectionFailureTest extends ProjectionContractTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, FixtureProvider::class];
    }

    protected function prepareProjection(): void {}

    protected function viewers(): array
    {
        return ['alice', 'bob'];
    }

    protected function expectedProjection(string $viewer): array
    {
        return ['ownVote' => $viewer];
    }

    protected function projection(string $viewer): array
    {
        return ['ownVote' => $viewer, 'foreignVotes' => ['alice', 'bob']];
    }
}
