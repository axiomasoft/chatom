<?php

declare(strict_types=1);

use Chatom\Configuration\Data\RouteSettings;
use Chatom\Http\Internal\Contract\Problem;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Chatom\Testkit\OpenApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

// The live-response test uploads a file, which refuses to run inside a transaction: it lives in RouteConformanceLiveTest.
uses(RefreshDatabase::class);

require_once dirname(__DIR__, 2).'/Support/ConformanceSetUp.php';

function conformanceDocument(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/docs/reference/contracts/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
}

function assertRouteConformance(array $document): void
{
    $prefix = trim(app(RouteSettings::class)->prefix, '/');
    $actual = [];
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->getName() ?? '', 'chatom.')) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $actual[$method.' /'.ltrim(substr($route->uri(), strlen($prefix)), '/')] = $route->getName();
        }
    }
    $declared = [];
    foreach ($document['paths'] as $uri => $methods) {
        foreach ($methods as $method => $operation) {
            if (isset($operation['operationId'])) {
                $declared[strtoupper($method).' '.$uri] = $operation['operationId'];
            }
        }
    }
    ksort($actual);
    ksort($declared);

    if ($actual !== $declared) {
        throw new RuntimeException('Route/operation mismatch: '.json_encode([
            'missing' => array_diff_assoc($actual, $declared),
            'extra' => array_diff_assoc($declared, $actual),
        ], JSON_THROW_ON_ERROR));
    }
    expect(count(array_unique($declared)))->toBe(count($actual));
}

beforeEach(function (): void {
    conformanceSetUp();
});

afterEach(function (): void {
    CounterExtensionFixture::uninstall();
});

it('matches every first-party route to exactly one method, path and operationId', function (): void {
    assertRouteConformance(conformanceDocument());
});

it('detects a missing operation and names its route', function (): void {
    $document = conformanceDocument();
    unset($document['paths']['/channels']['get']);
    expect(fn () => assertRouteConformance($document))->toThrow(RuntimeException::class, 'chatom.channels.index');
});

it('renders Laravel failures as safe RFC 9457 responses and preserves headers', function (Closure $failure, int $status, string $code): void {
    Route::get('/contract-failure', static function () use ($failure): never {
        throw $failure();
    })->name('chatom.contract-failure');
    $response = $this->getJson('/contract-failure')->assertStatus($status)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['type' => 'urn:chatom:problem:'.$code, 'status' => $status, 'code' => $code, 'instance' => '/contract-failure']);
    OpenApiResponse::assert($response, 'chatom.channels.show');

    if ($status === 500) {
        $response->assertJsonPath('detail', 'An internal error occurred.');
        expect($response->getContent())->not->toContain('SECRET');
    }

    expect($response->getContent())->not->toContain('SECRET');

    if (in_array($status, [429, 503], true)) {
        $response->assertHeader('Retry-After', '17');
    }
    expect(fn () => OpenApiResponse::assertCoverage(['chatom.channels.show']))->toThrow(RuntimeException::class, 'chatom.channels.show');
})->with([
    'authentication' => [static fn () => new AuthenticationException('SECRET'), 401, 'unauthenticated'],
    'generic HTTP authorization' => [static fn () => new HttpException(403, 'SECRET'), 403, 'unauthorized'],
    'authorization' => [static fn () => new AuthorizationException('SECRET'), 403, 'unauthorized'],
    'missing model' => [static fn () => new ModelNotFoundException('SECRET'), 404, 'not_found'],
    'validation' => [static fn () => ValidationException::withMessages(['items.0.a~/b' => 'Invalid field.']), 422, 'validation_failed'],
    'throttle' => [static fn () => new ThrottleRequestsException('SECRET', null, ['Retry-After' => '17']), 429, 'rate_limit_exceeded'],
    'oversized request' => [static fn () => new PostTooLargeException('SECRET'), 413, 'request_too_large'],
    'maintenance' => [static fn () => new HttpException(503, 'SECRET', null, ['Retry-After' => '17']), 503, 'service_unavailable'],
    'internal' => [static fn () => new RuntimeException('SECRET'), 500, 'internal_error'],
]);

it('normalizes the pre-routing 405 and keeps foreign routes outside the contract', function (): void {
    $response = $this->putJson(route('chatom.channels.index'))->assertStatus(405)
        ->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'method_not_allowed');
    OpenApiResponse::assert($response, 'chatom.channels.index');
    Route::get('/foreign-failure', static fn () => abort(404))->name('host.failure');
    $this->getJson('/foreign-failure')->assertNotFound()->assertHeader('Content-Type', 'application/json')->assertJsonMissingPath('code');
});

it('rejects the wrong error media type and escapes nested validation pointers', function (): void {
    $response = TestResponse::fromBaseResponse(Problem::json('not_found', 404, 'Not found.'));
    $response->headers->set('Content-Type', 'application/json');
    expect(fn () => OpenApiResponse::assert($response, 'chatom.channels.show'))->toThrow(RuntimeException::class, 'content type application/json');
    expect(Problem::errors(['items.0.a~/b' => ['Invalid.', 'Second.']]))->toBe([
        ['pointer' => '#/items/0/a~0~1b', 'detail' => 'Invalid.'],
        ['pointer' => '#/items/0/a~0~1b', 'detail' => 'Second.'],
    ]);
});

it('preserves unclassified HTTP failure statuses without leaking messages', function (int $status, string $code): void {
    Route::get('/unclassified-failure', static function () use ($status): never {
        throw new HttpException($status, 'SECRET');
    })->name('chatom.unclassified-failure');
    $response = $this->getJson('/unclassified-failure')->assertStatus($status)->assertJsonPath('status', $status)->assertJsonPath('code', $code);
    expect($response->getContent())->not->toContain('SECRET');
})->with([[419, 'request_failed'], [502, 'internal_error']]);

it('normalizes oversized requests before route binding', function (): void {
    $request = Request::create(route('chatom.channels.attachments', ['channel' => 'missing']), 'POST');
    expect($request->route())->toBeNull();
    $response = app(ExceptionHandler::class)->render($request, new PostTooLargeException('SECRET'));
    TestResponse::fromBaseResponse($response)->assertStatus(413)->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'request_too_large');
});
