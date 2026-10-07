<?php

declare(strict_types=1);

use Chatom\Http\Requests\ChatomFormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('preserves repeated exception response headers', function (): void {
    Route::get('/chatom-header-boundary', static function (): never {
        throw new HttpException(401, headers: ['WWW-Authenticate' => ['Bearer', 'Basic']]);
    })->name('chatom.header-boundary');

    $response = $this->getJson('/chatom-header-boundary');

    $response->assertStatus(401);
    expect($response->headers->all('WWW-Authenticate'))->toBe(['Bearer', 'Basic']);
});

it('preserves the default detail for a falsy validation message', function (): void {
    $request = new class extends ChatomFormRequest
    {
        public function reject(): void
        {
            $this->failedValidation(Validator::make([], ['value' => 'required'], ['value.required' => '0']));
        }
    };

    try {
        $request->reject();
        test()->fail('Expected a validation response.');
    } catch (HttpResponseException $exception) {
        $body = json_decode($exception->getResponse()->getContent(), true);
        expect($body['detail'])->toBe('The given data was invalid.');
    }
});
