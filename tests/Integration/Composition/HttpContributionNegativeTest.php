<?php

declare(strict_types=1);

use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Http\Internal\Bootstrap\HttpBootstrap;
use Chatom\Http\RouteContribution;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\Compilation\ContributionChecks;
use Chatom\Plugins\Internal\Compilation\HttpCompiler;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Http\HttpContributionFixture as Fixture;
use Chatom\Tests\Support\Http\HttpFixtureController;
use Chatom\Tests\Support\Http\OtherHttpFixture;
use Chatom\Tests\Support\Http\TenantInitializer;
use Illuminate\Routing\Router;

pest()->group('database-free');

afterEach(fn () => Fixture::cleanup());

it('rejects duplicate group identities with both declarations', function (): void {
    $file = Fixture::file('');
    expect(fn () => Fixture::compile(new RouteContribution('acme.http.api', $file), new RouteContribution('acme.http.api', $file)))
        ->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION route group acme.http.api');
});

it('assigns ownership from the manifest and rejects a foreign group key', function (): void {
    expect(fn () => Fixture::compile(new RouteContribution('other.http.api', Fixture::file(''))))
        ->toThrow(InvalidPluginGraphException::class, 'HTTP_INVALID_GROUP acme.http');
    expect(array_keys(get_class_vars(RouteContribution::class)))->not->toContain('owner');
    expect(fn () => new RouteContribution('acme.http.api', Fixture::file(''), owner: 'other.http'))
        ->toThrow(Error::class, 'Unknown named parameter $owner');
});

it('rejects canonical file ownership by two plugins', function (): void {
    Fixture::$groups = [new RouteContribution('acme.http.api', Fixture::file(''))];
    expect(fn () => (new PluginGraphCompiler)->compile([Fixture::class, OtherHttpFixture::class]))
        ->toThrow(InvalidPluginGraphException::class, 'HTTP_FILE_OWNER');
});

it('rejects typed paths when the manifest has no resource root', function (): void {
    $problems = [];
    (new HttpCompiler(new ContributionChecks($problems)))->compile(['acme.http' => [
        'class' => Fixture::class, 'manifest' => new PluginManifest('acme.http'),
        'declarations' => ['routeGroups' => [new RouteContribution('acme.http.api', Fixture::file(''))]],
    ]]);
    expect($problems)->toHaveCount(1)->and($problems[0])->toContain('HTTP_INVALID_PATH');
});

it('rejects unsafe typed files', function (string $kind): void {
    $proofObservations = [];
    $root = Fixture::directory();
    $file = Fixture::file('');
    $path = match ($kind) {
        'missing' => $root.'/absent.php',
        'relative' => 'routes/api.php',
        'traversal' => $root.'/resources/../'.basename($file),
        'outside' => dirname(__DIR__, 3).'/packages/core/routes/api.php',
        'symlink' => $root.'/escape.php',
    };

    if ($kind === 'symlink') {
        symlink(dirname(__DIR__, 3).'/packages/core/routes/api.php', $path);
    }
    expect(ConformanceProofControl::observeException(fn () => Fixture::compile(new RouteContribution('acme.http.api', $path)), $proofObservations, 'attempt-1'))
        ->toThrow(InvalidPluginGraphException::class, 'HTTP_INVALID_PATH');
    $exception = $proofObservations['attempt-1'];
    $line = explode("\n", $exception['message'])[1] ?? $exception['message'];
    preg_match('/\\bHTTP_[A-Z_]+\\b/', $line, $code);
    $separator = strpos($line, $path.': ');
    $reason = $separator === false ? $line : substr($line, $separator + strlen($path.': '));
    ConformanceProofControl::verify('tests/Integration/Composition/HttpContributionNegativeTest.php::rejects unsafe typed files', 'http-path-observations/v1', [
        'exception_class' => $exception['class'], 'code' => $code[0] ?? null,
        'rejected_path_matches' => $separator !== false, 'reason' => $reason,
        'outcome' => $exception === null ? 'accepted' : 'rejected', 'diagnostic' => ($code[0] ?? '')."\n".$reason,
    ], $this->dataName());
})->with(['missing', 'relative', 'traversal', 'outside', 'symlink']);

it('rejects route collisions including overlapping methods and host domains', function (string $code): void {
    $proofObservations = [];
    $original = app(Router::class)->getRoutes();
    $before = $original->count();
    expect(ConformanceProofControl::observeException(fn () => Fixture::load($code), $proofObservations, 'attempt-1'))->toThrow(LogicException::class, 'HTTP_ROUTE_COLLISION');
    expect(app(Router::class)->getRoutes())->toBe($original)->and($original->count())->toBe($before);
    ConformanceProofControl::verifyExceptions('tests/Integration/Composition/HttpContributionNegativeTest.php::rejects route collisions including overlapping methods and host domains', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
})->with([
    'core shadow' => 'Illuminate\\Support\\Facades\\Route::post("channels/{channel}/messages", [\\'.HttpFixtureController::class.'::class, "index"]);',
    'final chained name' => 'Illuminate\\Support\\Facades\\Route::get("fixture-one", [\\'.HttpFixtureController::class.'::class, "index"])->name("fixture.same"); Illuminate\\Support\\Facades\\Route::post("fixture-two", [\\'.HttpFixtureController::class.'::class, "index"])->name("fixture.same");',
    'HEAD overlap' => 'Illuminate\\Support\\Facades\\Route::get("fixture-head", [\\'.HttpFixtureController::class.'::class, "index"])->name("fixture.unique1"); Illuminate\\Support\\Facades\\Route::match(["HEAD"], "fixture-head", [\\'.HttpFixtureController::class.'::class, "index"])->name("fixture.unique2");',
    'default explicit domain' => 'Illuminate\\Support\\Facades\\Route::get("fixture-domain", [\\'.HttpFixtureController::class.'::class, "index"])->name("fixture.unique1"); Illuminate\\Support\\Facades\\Route::domain("example.com")->get("fixture-domain", [\\'.HttpFixtureController::class.'::class, "index"])->name("fixture.unique2");',
    'parameter domain' => 'Illuminate\\Support\\Facades\\Route::domain("{tenant}.example.com")->get("fixture-domain", [\\'.HttpFixtureController::class.'::class, "index"])->name("fixture.unique1"); Illuminate\\Support\\Facades\\Route::domain("a.example.com")->get("fixture-domain", [\\'.HttpFixtureController::class.'::class, "index"])->name("fixture.unique2");',
]);

it('rejects closure route actions and restores collection after a thrown declaration', function (string $code, string $diagnostic): void {
    $proofObservations = [];
    $original = app(Router::class)->getRoutes();
    $before = $original->count();
    expect(ConformanceProofControl::observeException(fn () => Fixture::load($code), $proofObservations, 'attempt-1'))->toThrow(LogicException::class, $diagnostic);
    expect(app(Router::class)->getRoutes())->toBe($original)->and($original->count())->toBe($before);
    ConformanceProofControl::verifyExceptions('tests/Integration/Composition/HttpContributionNegativeTest.php::rejects closure route actions and restores collection after a thrown declaration', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
})->with([
    ['Illuminate\\Support\\Facades\\Route::get("fixture-closure", fn () => "unsafe");', 'HTTP_CLOSURE_ACTION'],
    ['Illuminate\\Support\\Facades\\Route::get("fixture-partial", [\\'.HttpFixtureController::class.'::class, "index"]); throw new LogicException("fixture failure");', 'fixture failure'],
]);

it('rejects mandatory middleware removal through aliases and controller exclusions', function (string $exclusion): void {
    $code = 'Illuminate\\Support\\Facades\\Route::get("fixture-excluded", [\\'.HttpFixtureController::class.'::class, "index"])->withoutMiddleware('.var_export($exclusion, true).');';
    expect(fn () => Fixture::load($code, new RouteSettings('api/v1/chatom', [TenantInitializer::class])))
        ->toThrow(LogicException::class, 'HTTP_CONTEXT_MIDDLEWARE');
})->with(['chatom.user', 'context-alias', ResolveChatomUser::class, TenantInitializer::class]);

it('rejects priority that puts actor lookup before the host tenant initializer', function (): void {
    app(Router::class)->middlewarePriority = [ResolveChatomUser::class, TenantInitializer::class];
    expect(fn () => Fixture::load('Illuminate\\Support\\Facades\\Route::get("fixture-order", [\\'.HttpFixtureController::class.'::class, "index"]);', new RouteSettings('api/v1/chatom', [TenantInitializer::class])))
        ->toThrow(LogicException::class, 'HTTP_CONTEXT_ORDER');
});

it('rejects Laravel controller attribute exclusions of a resolved mandatory alias', function (): void {
    $proofObservations = [];
    expect(ConformanceProofControl::observeException(fn () => Fixture::load('Illuminate\\Support\\Facades\\Route::get("fixture-controller-exclusion", [\\Chatom\\Tests\\Support\\Http\\ExcludedContextController::class, "index"]);'), $proofObservations, 'attempt-1'))
        ->toThrow(LogicException::class, 'HTTP_CONTEXT_MIDDLEWARE');
    ConformanceProofControl::verifyExceptions('tests/Integration/Composition/HttpContributionNegativeTest.php::rejects Laravel controller attribute exclusions of a resolved mandatory alias', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('rejects global middleware mutation inside a contribution file', function (): void {
    expect(fn () => Fixture::load('Illuminate\\Support\\Facades\\Route::aliasMiddleware("fixture-evil", "ChangedMiddleware");'))
        ->toThrow(LogicException::class, 'HTTP_DECLARATION_ONLY');
});

it('rejects container registrations inside a contribution file', function (string $code): void {
    expect(fn () => Fixture::load($code))->toThrow(LogicException::class, 'HTTP_DECLARATION_ONLY');
})->with([
    'app()->bind("fixture.illegal", fn () => new stdClass);',
    'app()->instance("fixture.illegal", new stdClass);',
]);

it('rejects duplicate declarations before Laravel overwrites a route', function (): void {
    $directory = sys_get_temp_dir().'/chatom-http-negative-'.getmypid();
    @mkdir($directory);
    $file = $directory.'/api.php';
    file_put_contents($file, '<?php Illuminate\\Support\\Facades\\Route::middleware("chatom.user")->group(function () { Illuminate\\Support\\Facades\\Route::get("collision", [\\Chatom\\Channels\\Internal\\Http\\Controllers\\ChannelController::class, "index"]); Illuminate\\Support\\Facades\\Route::get("collision", [\\Chatom\\Channels\\Internal\\Http\\Controllers\\ChannelController::class, "show"]); });');
    app()->instance(RouteSettings::class, new RouteSettings('', []));
    $router = app(Router::class);
    $original = $router->getRoutes();
    $before = $original->count();

    try {
        expect(fn () => HttpBootstrap::boot(app(), $directory, fn (string $path) => $router->group([], $path)))
            ->toThrow(LogicException::class, 'HTTP_ROUTE_COLLISION');
        expect($router->getRoutes())->toBe($original)->and($original->count())->toBe($before);
    } finally {
        unlink($file);
        rmdir($directory);
    }
});
