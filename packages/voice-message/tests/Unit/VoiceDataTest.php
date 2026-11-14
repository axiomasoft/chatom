<?php

declare(strict_types=1);

use Chatom\VoiceMessage\Data\VoiceMessageData;
use Illuminate\Support\Facades\Validator;

/*
|--------------------------------------------------------------------------
| VoiceMessageData — hand-rolled illuminate-only round-trip + rules()
|--------------------------------------------------------------------------
|
| VoiceMessageData is the render-only payload of the `chatom.voice-message` node,
| the audio analogue of the in-core ImageData minus `alt`: it holds
| only the `attachmentIndex` into the message's attachments[]. Like ImageData it
| is `final readonly`, hand-rolled (no spatie/laravel-data), so this mirrors
| ExtensionDataTest's ImageData coverage — fromArray()->toArray() round-trip,
| the missing/invalid-index defaulting, and the rules() the DocumentValidator
| runs at the write boundary (attachmentIndex required|integer|min:0).
|
| rules() returns Laravel rule arrays, evaluated through a real Validator (the
| framework is booted under Testbench); no DB. A Unit test.
*/

/**
 * Evaluate a payload's rules() against a raw data array exactly as the
 * DocumentValidator does at the write boundary.
 *
 * @param  array<string, mixed>  $data
 */
function voicePayloadFails(VoiceMessageData $payload, array $data): bool
{
    return Validator::make($data, $payload->rules())->fails();
}

// ===========================================================================
// round-trip — fromArray()->toArray() preserves the index
// ===========================================================================

it('round-trips VoiceMessageData through fromArray()->toArray()', function (): void {
    $data = ['attachmentIndex' => 2];

    $voice = VoiceMessageData::fromArray($data);

    expect($voice->attachmentIndex)->toBe(2)
        ->and($voice->toArray())->toBe($data);
});

// ===========================================================================
// defaults — a missing or non-int attachmentIndex collapses to 0 (mirror ImageData)
// ===========================================================================

it('defaults VoiceMessageData attachmentIndex to 0 when absent', function (): void {
    $voice = VoiceMessageData::fromArray([]);

    expect($voice->attachmentIndex)->toBe(0)
        ->and($voice->toArray())->toBe(['attachmentIndex' => 0]);
});

it('coerces a non-integer attachmentIndex to 0 on fromArray()', function (mixed $index): void {
    $voice = VoiceMessageData::fromArray(['attachmentIndex' => $index]);

    expect($voice->attachmentIndex)->toBe(0);
})->with([
    'string' => ['3'],
    'float' => [1.5],
    'null' => [null],
    'bool' => [true],
    'array' => [[1]],
]);

// ===========================================================================
// rules() — attachmentIndex required|integer|min:0
// ===========================================================================

it('requires a non-negative integer attachmentIndex on VoiceMessageData', function (mixed $index, bool $shouldFail): void {
    $data = ['attachmentIndex' => $index];

    expect(voicePayloadFails(VoiceMessageData::fromArray($data), $data))->toBe($shouldFail);
})->with([
    'zero' => [0, false],
    'positive' => [3, false],
    'numeric string' => ['3', true],
    'negative' => [-1, true],
    'string' => ['x', true],
]);

it('fails validation when attachmentIndex is missing (required)', function (): void {
    expect(voicePayloadFails(VoiceMessageData::fromArray([]), []))->toBeTrue();
});

it('exposes exactly the attachmentIndex rule shape', function (): void {
    expect(VoiceMessageData::fromArray([])->rules())
        ->toBe(['attachmentIndex' => ['required', 'integer:strict', 'min:0']]);
});
