<?php

declare(strict_types=1);
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Messages\Internal\Reads\TransactionEventsServiceProvider;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Application;

/** @return list<string> */
function firstPartyListenerViolations(string $root): array
{
    $violations = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        foreach (file($file->getPathname()) ?: [] as $index => $line) {
            if (preg_match('/(?:Event::(?:listen|subscribe)|\$events->listen)\s*\(/', $line) === 1) {
                $violations[] = $file->getPathname().':'.($index + 1);
            }
        }
    }

    sort($violations);

    return $violations;
}

it('has no first party event listeners in package sources', function (): void {
    $violations = [];

    foreach ((glob(dirname(__DIR__, 2).'/packages/*/src') ?: []) as $root) {
        $violations = [...$violations, ...firstPartyListenerViolations($root)];
    }

    expect($violations)->toBe([]);
});

it('detects the listener fixture at its exact line', function (): void {
    $path = __DIR__.'/fixtures/listeners/Violation.php';

    expect(firstPartyListenerViolations(dirname($path)))->toBe([$path.':9']);
});

it('registers only framework transaction lifecycle hooks through the event provider', function (): void {
    $provider = new TransactionEventsServiceProvider(new Application);

    expect($provider->listens())->toBe([
        TransactionBeginning::class => [TransactionEpochs::class.'@began'],
        TransactionCommitted::class => [TransactionEpochs::class.'@ended'],
        TransactionRolledBack::class => [TransactionEpochs::class.'@ended'],
    ])->and($provider->shouldDiscoverEvents())->toBeFalse();
});

it('retains transaction hooks independently of a host event cache', function (): void {
    $app = new class extends Application
    {
        public function eventsAreCached(): bool
        {
            return true;
        }

        public function getCachedEventsPath(): string
        {
            throw new LogicException('Infrastructure hooks must not depend on cached domain events.');
        }
    };
    $provider = new TransactionEventsServiceProvider($app);

    expect($provider->getEvents())->toBe($provider->listens())->toHaveCount(3);
});
