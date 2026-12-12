<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStart;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Unit\Operations\Pipeline\Support\Observer;
use Chatom\Tests\Unit\Operations\Pipeline\Support\Resolver;
use Chatom\Tests\Unit\Operations\Pipeline\Support\SendInput;

use function Chatom\Tests\Unit\Operations\Pipeline\Support\compile;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\initialize;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\plugins;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\trace;

require_once __DIR__.'/Support/fixtures.php';

pest()->group('database-free');

it('preserves phase order across cached definitions and isolates different pipelines', function (): void {
    $codec = new DefinitionsCodec;
    $original = compile(plugins())->get('message.send');
    $restored = $codec->decode($codec->encode($original));
    $other = compile([])->get('message.send');

    foreach (Phase::ordered() as $phase) {
        expect($restored->phase($phase))->toEqual($original->phase($phase));
    }

    expect($other->phase(Phase::Validate))->not->toEqual($original->phase(Phase::Validate))
        ->and($restored->phase(Phase::Validate)[0])->not->toBe($original->phase(Phase::Validate)[0]);
});

it('releases replaced pipelines after looking up their stages', function (): void {
    $pipeline = compile(plugins())->get('message.send');
    $pipeline->phase(Phase::Validate);
    $reference = WeakReference::create($pipeline);
    unset($pipeline);

    expect($reference->get())->toBeNull();
});

it('completes changed projections once before recording, including when a receipt is retried', function (): void {
    [$db, $receipts] = initialize();
    $runner = new OperationRunner(
        compile(plugins()), new Resolver, $db, $receipts, new Observer, new RejectionReasons([]),
        static fn (Closure $work): mixed => $work(),
        complete: static function (RunningOperation $operation) use ($db): void {
            expect($operation->phase())->toBe(Phase::Project)
                ->and($db->level('main'))->toBeGreaterThan(0);
            $db->rows[] = 'completed:'.$operation->operationId();
        },
    );

    trace(static function () use ($runner): void {
        foreach (['original' => 'hello', 'retry' => 'hello', 'noop' => 'same'] as $id => $body) {
            $runner->run(new OperationStart(
                'message.send', $id, SpaceId::from('default'), 'main', ActorRef::of('user', 7),
                ActorKind::Human, new SendInput(null, $body, $id === 'noop' ? null : 'k-1'),
            ));
        }
    });

    expect($db->rows)->toBe(['message:m1:hello', 'mention:m1', 'completed:original', 'outbox:message.created:m1']);
});
