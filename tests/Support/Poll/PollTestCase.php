<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Poll;

use Chatom\ChatomServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\Tests\TestCase;
use Illuminate\Foundation\Application;

/**
 * The explicit two-package consumer harness for the chatom/poll suites — core's
 * ChatomServiceProvider plus the companion PollServiceProvider (which pushes the
 * chatom.poll definition into config and loads the poll migrations).
 *
 * NOTE: the in-tree poll suites (tests/Feature/Poll) run under the SHARED
 * Chatom\Tests\TestCase, which already registers PollServiceProvider for the whole
 * monorepo run (one base class, no parallel hierarchy — Pest forbids binding two
 * concrete test-case classes onto one file). This class is the standalone harness a
 * spun-off chatom/poll package would ship with its OWN Pest root.
 *
 * @see TestCase the shared base that already wires PollServiceProvider
 */
abstract class PollTestCase extends TestCase
{
    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            ChatomServiceProvider::class,
            PollServiceProvider::class,
        ];
    }
}
