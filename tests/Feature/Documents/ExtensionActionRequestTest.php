<?php

declare(strict_types=1);

use Chatom\Documents\Internal\Http\Requests\ExtensionActionRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

pest()->group('database-free');

it('preserves decoded JSON action values without coercing null, flags or nested arrays', function (mixed $value): void {
    $request = new ExtensionActionRequest;
    $request->setValidator(Validator::make([
        'action_id' => 'vote', 'idempotency_key' => 'test-key', 'value' => $value,
    ], $request->rules()));

    expect($request->value())->toBe($value);
})->with([
    'null' => [null], 'false' => [false], 'zero' => [0], 'string zero' => ['0'],
    'nested' => [['nested' => ['flag' => false, 'ids' => [0, '0', null]]]],
]);

it('rejects a non-JSON object at the action request boundary', function (): void {
    $request = new ExtensionActionRequest;
    $request->setValidator(Validator::make([
        'action_id' => 'vote', 'idempotency_key' => 'test-key', 'value' => new stdClass,
    ], $request->rules()));

    expect(fn () => $request->value())->toThrow(ValidationException::class, 'The value must be decoded JSON.');
});
