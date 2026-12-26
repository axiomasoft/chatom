<?php

declare(strict_types=1);

use Chatom\Attachments\Data\ImageData;
use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Data\LinkCardData;
use Illuminate\Support\Facades\Validator;

/*
|--------------------------------------------------------------------------
| Extension payload DTOs — hand-rolled illuminate-only round-trip + rules()
|--------------------------------------------------------------------------
|
| LinkCardData and ImageData are the two in-core render-only payloads (A8),
| `final readonly` like AttachmentData (no spatie/laravel-data). Pins the
| fromArray()->toArray() round-trip and the rules() the DocumentValidator runs
| at the write boundary — notably that url is required and url/imageUrl protocols
| are allowlisted (a javascript: imageUrl is invalid).
|
| rules() returns Laravel rule arrays, so they are evaluated through a real
| Validator (the framework is booted under Testbench); no DB. A Unit test.
*/

/**
 * Evaluate a payload's rules() against a raw data array exactly as the
 * DocumentValidator does at the write boundary.
 *
 * @param  array<string, mixed>  $data
 */
function payloadFails(MessageNodePayload $payload, array $data): bool
{
    return Validator::make($data, $payload->rules())->fails();
}

// ===========================================================================
// LinkCardData — round-trip
// ===========================================================================

it('round-trips LinkCardData through fromArray()->toArray()', function (): void {
    $data = [
        'url' => 'https://chatom.dev',
        'title' => 'Chatom',
        'description' => 'Rich messages',
        'imageUrl' => 'https://chatom.dev/cover.png',
    ];

    $card = LinkCardData::fromArray($data);

    expect($card->url)->toBe('https://chatom.dev')
        ->and($card->title)->toBe('Chatom')
        ->and($card->description)->toBe('Rich messages')
        ->and($card->imageUrl)->toBe('https://chatom.dev/cover.png')
        ->and($card->toArray())->toBe($data);
});

it('fills optional LinkCardData fields with null when absent', function (): void {
    $card = LinkCardData::fromArray(['url' => 'https://chatom.dev']);

    expect($card->url)->toBe('https://chatom.dev')
        ->and($card->title)->toBeNull()
        ->and($card->description)->toBeNull()
        ->and($card->imageUrl)->toBeNull()
        ->and($card->toArray())->toBe([
            'url' => 'https://chatom.dev',
            'title' => null,
            'description' => null,
            'imageUrl' => null,
        ]);
});

// ===========================================================================
// LinkCardData — rules(): url required + url/imageUrl protocols allowlisted
// ===========================================================================

it('requires url on LinkCardData', function (): void {
    $card = LinkCardData::fromArray([]);

    expect(payloadFails($card, []))->toBeTrue();
});

it('accepts an http(s) url on LinkCardData', function (string $url): void {
    $card = LinkCardData::fromArray(['url' => $url]);

    expect(payloadFails($card, ['url' => $url]))->toBeFalse();
})->with([
    'https' => ['https://chatom.dev'],
    'http' => ['http://chatom.dev'],
]);

it('rejects a non-http(s) url protocol on LinkCardData', function (string $url): void {
    $card = LinkCardData::fromArray(['url' => $url]);

    expect(payloadFails($card, ['url' => $url]))->toBeTrue();
})->with([
    'javascript' => ['javascript:alert(1)'],
    'data' => ['data:text/html,<script>'],
    'ftp' => ['ftp://chatom.dev'],
]);

it('rejects a javascript: imageUrl on LinkCardData', function (): void {
    $data = ['url' => 'https://chatom.dev', 'imageUrl' => 'javascript:alert(1)'];

    expect(payloadFails(LinkCardData::fromArray($data), $data))->toBeTrue();
});

it('accepts a well-formed LinkCardData with an http(s) imageUrl', function (): void {
    $data = ['url' => 'https://chatom.dev', 'imageUrl' => 'https://chatom.dev/cover.png'];

    expect(payloadFails(LinkCardData::fromArray($data), $data))->toBeFalse();
});

// ===========================================================================
// ImageData — round-trip + attachmentIndex/alt shape
// ===========================================================================

it('round-trips ImageData through fromArray()->toArray()', function (): void {
    $data = ['attachmentIndex' => 2, 'alt' => 'a kitten'];

    $image = ImageData::fromArray($data);

    expect($image->attachmentIndex)->toBe(2)
        ->and($image->alt)->toBe('a kitten')
        ->and($image->toArray())->toBe($data);
});

it('defaults ImageData attachmentIndex to 0 and alt to null when absent', function (): void {
    $image = ImageData::fromArray([]);

    expect($image->attachmentIndex)->toBe(0)
        ->and($image->alt)->toBeNull()
        ->and($image->toArray())->toBe(['attachmentIndex' => 0, 'alt' => null]);
});

it('requires a non-negative integer attachmentIndex on ImageData', function (mixed $index, bool $shouldFail): void {
    $data = ['attachmentIndex' => $index];

    expect(payloadFails(ImageData::fromArray($data), $data))->toBe($shouldFail);
})->with([
    'zero' => [0, false],
    'positive' => [3, false],
    'numeric string' => ['3', true],
    'negative' => [-1, true],
    'string' => ['x', true],
]);

it('treats alt as an optional string on ImageData', function (): void {
    $data = ['attachmentIndex' => 0, 'alt' => 'caption'];

    expect(payloadFails(ImageData::fromArray($data), $data))->toBeFalse();
});

it('rejects an untrusted external url key on ImageData', function (mixed $url): void {
    $data = ['attachmentIndex' => 0, 'url' => $url];

    expect(payloadFails(ImageData::fromArray($data), $data))->toBeTrue();
})->with([
    'https url' => ['https://evil.test/tracker.png'],
    'empty string' => [''],
    'null' => [null],
]);
