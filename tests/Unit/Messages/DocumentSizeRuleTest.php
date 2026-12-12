<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Messages\Internal\Http\Requests\EditMessageRequest;
use Illuminate\Container\Container;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Validator;

pest()->group('database-free');

it('applies the document byte limit to the encoded payload with an inclusive boundary', function (int $offset, bool $unbounded, bool $passes): void {
    $document = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '猫']]]]];
    $max = strlen(json_encode($document, JSON_THROW_ON_ERROR)) + $offset;
    $container = new Container;
    $container->instance(MessageLimits::class, new MessageLimits(100, 10, $max, 5, $unbounded));
    $request = (new EditMessageRequest)->setContainer($container);
    $validator = new Validator(
        new Translator(new ArrayLoader, 'en'),
        ['content' => $document, 'revision' => 1],
        $request->rules(),
    );

    expect($validator->passes())->toBe($passes);

    if (! $passes) {
        expect($validator->errors()->first('content'))->toBe("The message content may not exceed {$max} bytes.");
    }
})->with([[0, false, true], [-1, false, false], [-1, true, true]]);

it('fails validation when the document payload cannot be JSON encoded', function (): void {
    $container = new Container;
    $container->instance(MessageLimits::class, new MessageLimits(100, 10, 1024, 5, false));
    $request = (new EditMessageRequest)->setContainer($container);
    $validator = new Validator(
        new Translator(new ArrayLoader, 'en'),
        ['content' => ['type' => 'doc', 'content' => [['type' => 'text', 'text' => "\xB1\x31"]]], 'revision' => 1],
        $request->rules(),
    );

    expect($validator->passes())->toBeFalse()
        ->and($validator->errors()->first('content'))->toBe('The message content must be valid JSON.');
});
