<?php

declare(strict_types=1);

use Chatom\Spaces\Concerns\CapturesTenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Finder\Finder;

/**
 * Every queued job chatom ships keeps the tenant it was dispatched in (D15, D27): it uses CapturesTenantContext,
 * captures in the constructor, verifies first in handle() — before any read — and carries ids, never a model, so the
 * worker can unserialize it without the tenant's database.
 */
final class UncapturedJobFixture implements ShouldQueue
{
    use SerializesModels;

    public function __construct(public Model $row) {}

    public function handle(): void
    {
        $this->row->refresh();
    }
}

final class LateVerifyingJobFixture implements ShouldQueue
{
    use CapturesTenantContext;

    public function __construct()
    {
        $this->captureTenantContext();
    }

    public function handle(): void
    {
        $read = 1;
        $this->verifyTenantContext();
        unset($read);
    }
}

/** @return list<class-string> */
function chatomQueuedJobs(): array
{
    $classes = [];

    foreach ((new Finder)->files()->in(dirname(__DIR__, 2).'/packages')->path('/src/')->name('*.php')->exclude(['vendor', 'tests']) as $file) {
        $source = $file->getContents();

        if (str_contains($source, 'ShouldQueue') && preg_match('/namespace\s+([^;]+);/', $source, $namespace) && preg_match('/\bclass\s+(\w+)/', $source, $class)) {
            $name = $namespace[1].'\\'.$class[1];

            if (class_exists($name) && (new ReflectionClass($name))->implementsInterface(ShouldQueue::class)) {
                $classes[] = $name;
            }
        }
    }
    sort($classes);

    return $classes;
}

/** The statements of a method body, without the braces. */
function chatomMethodBody(ReflectionMethod $method): string
{
    $lines = file((string) $method->getFileName()) ?: [];
    $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
    $open = strpos($source, '{');
    $close = strrpos($source, '}');

    return $open === false || $close === false ? '' : trim(substr($source, $open + 1, $close - $open - 1));
}

/**
 * @param  list<class-string>  $classes
 * @return list<string>
 */
function tenantCaptureViolations(array $classes): array
{
    $violations = [];

    foreach ($classes as $class) {
        $reflection = new ReflectionClass($class);
        $traits = class_uses_recursive($class);

        if (! in_array(CapturesTenantContext::class, $traits, true)) {
            $violations[] = $class.': does not use CapturesTenantContext';
        }

        if (in_array(SerializesModels::class, $traits, true)) {
            $violations[] = $class.': uses SerializesModels';
        }

        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();

            foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $named) {
                if ($named instanceof ReflectionNamedType && is_a($named->getName(), Model::class, true)) {
                    $violations[] = $class.'::$'.$parameter->getName().': carries a model';
                }
            }
        }

        if (! str_contains(chatomMethodBody($reflection->getConstructor() ?? throw new LogicException($class)), '$this->captureTenantContext();')) {
            $violations[] = $class.': the constructor does not capture the tenant';
        }

        if (! $reflection->hasMethod('handle') || ! str_starts_with(chatomMethodBody($reflection->getMethod('handle')), '$this->verifyTenantContext();')) {
            $violations[] = $class.': handle() does not verify the tenant first';
        }
    }

    return $violations;
}

it('finds the queued jobs chatom ships', function (): void {
    expect(chatomQueuedJobs())->toContain(
        'Chatom\\Agents\\Internal\\Jobs\\RunAgentHandler',
        'Chatom\\Authorization\\Internal\\Jobs\\ReauthorizeScopedWork',
        'Chatom\\Webhooks\\Internal\\Jobs\\DeliverWebhook',
    );
});

it('captures the tenant in every queued chatom job and verifies it before any read', function (): void {
    expect(tenantCaptureViolations(chatomQueuedJobs()))->toBe([]);
});

it('detects an uncaptured job and a job that reads before it verifies', function (): void {
    expect(tenantCaptureViolations([UncapturedJobFixture::class, LateVerifyingJobFixture::class]))->toBe([
        UncapturedJobFixture::class.': does not use CapturesTenantContext',
        UncapturedJobFixture::class.': uses SerializesModels',
        UncapturedJobFixture::class.'::$row: carries a model',
        UncapturedJobFixture::class.': the constructor does not capture the tenant',
        UncapturedJobFixture::class.': handle() does not verify the tenant first',
        LateVerifyingJobFixture::class.': handle() does not verify the tenant first',
    ]);
});
