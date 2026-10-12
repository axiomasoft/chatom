<?php

declare(strict_types=1);

namespace Chatom\Testkit\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** Exercise a handler through its authorized action boundary, including receipts. */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
abstract class HandlerContractTestCase extends PackageTestCase
{
    abstract protected function prepareAction(): void;

    /** @return TestResponse<Response> */
    abstract protected function performAction(string $key, bool $authorized): TestResponse;

    /**
     * DB rows, emitted effects and external spy calls that this action can change.
     *
     * @return array<string, mixed>
     */
    abstract protected function effects(): array;

    public function test_same_action_key_replays(): void
    {
        $this->prepareAction();
        $before = $this->effects();
        $first = $this->performAction('contract-replay', true)->assertSuccessful()->json();
        $after = $this->effects();
        self::assertNotEquals($before, $after, 'The fixture must exercise a real write.');
        $second = $this->performAction('contract-replay', true)->assertSuccessful()->json();
        self::assertEquals($first, $second);
        self::assertEquals($after, $this->effects(), 'Replay wrote additional effects.');
    }

    public function test_unauthorized_writes_nothing(): void
    {
        $this->prepareAction();
        $before = $this->effects();
        // Refused either way: 403 when the caller may view the channel, 404 when it may not (the invisible channel
        // answers like a missing one).
        self::assertContains($this->performAction('contract-denied', false)->baseResponse->getStatusCode(), [403, 404], 'An unauthorized action was not refused.');
        self::assertEquals($before, $this->effects(), 'An unauthorized action produced effects.');
    }
}
