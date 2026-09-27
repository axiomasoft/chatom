<?php

declare(strict_types=1);

use Chatom\Tests\Golden\Support\GoldenFiles;
use Chatom\Tests\Golden\Support\GoldenWorld;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

// Attachment storage refuses uploads inside a caller-owned transaction.
uses(DatabaseMigrations::class);

afterEach(function (): void {
    Carbon::setTestNow();
    Str::createUuidsNormally();
});

it('preserves the committed attachment upload REST contract', function (): void {
    $world = new GoldenWorld($this);
    $name = 'chatom.channels.attachments';
    $route = app('router')->getRoutes()->getByName($name);
    expect($route->methods()[0])->toBe('POST');
    $response = $this->post(route($name, ['channel' => $world->channel]), ['file' => UploadedFile::fake()->create('golden.txt', 1, 'text/plain')], ['Accept' => 'application/json', 'X-Chatom-Actor' => fakeId('alice')])->assertCreated();
    GoldenFiles::assert('rest/'.$name.'.success.json', [
        'request' => ['method' => $route->methods()[0], 'uri_template' => $route->uri(), 'body' => ['file' => ['name' => 'golden.txt', 'size' => 1024, 'type' => 'text/plain']]],
        'status' => $response->status(), 'headers' => ['content-type' => $response->headers->get('content-type')], 'body' => $response->json(),
    ]);
});
