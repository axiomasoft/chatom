<?php

declare(strict_types=1);

use Chatom\Poll\Models\Internal\PollExtension;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\Finder\Finder;

final class QueuedPollModelFixture implements ShouldQueue
{
    public function __construct(public PollExtension $poll) {}
}

/** @param list<class-string> $classes @return list<string> */
function queuedPollModels(array $classes): array
{
    $violations = [];
    foreach ($classes as $class) {
        $reflection = new ReflectionClass($class);

        if (! $reflection->implementsInterface(ShouldQueue::class)) {
            continue;
        }
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
            foreach ($types as $named) {
                if ($named instanceof ReflectionNamedType && str_starts_with($named->getName(), 'Chatom\\Poll\\') && is_a($named->getName(), Model::class, true)) {
                    $violations[] = $class.'::$'.$parameter->getName();
                }
            }
        }
    }

    return $violations;
}

it('keeps poll models out of queued job constructors', function (): void {
    $classes = [];
    foreach ((new Finder)->files()->in(dirname(__DIR__, 2).'/packages')->path('/src/')->name('*.php')->exclude(['vendor', 'tests']) as $file) {
        $source = $file->getContents();

        if (str_contains($source, 'ShouldQueue') && preg_match('/namespace\s+([^;]+);/', $source, $namespace) && preg_match('/\bclass\s+(\w+)/', $source, $class)) {
            $classes[] = $namespace[1].'\\'.$class[1];
        }
    }
    expect(queuedPollModels($classes))->toBe([]);
});

it('detects a queued poll model in the negative fixture', function (): void {
    expect(queuedPollModels([QueuedPollModelFixture::class]))->toBe([QueuedPollModelFixture::class.'::$poll']);
});
