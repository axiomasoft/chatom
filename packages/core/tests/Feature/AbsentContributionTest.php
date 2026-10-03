<?php

declare(strict_types=1);

use Chatom\Messages\Internal\Http\Requests\SendMessageRequest;

it('knows no media field: without a contributor a send needs a body or content', function (): void {
    $request = SendMessageRequest::create('/', 'POST', ['attachments' => [['type' => 'image', 'url' => 'token', 'size_bytes' => 1]]]);

    $rules = $request->rules();

    expect($rules)->not->toHaveKey('attachments')
        ->and($rules['body'][0])->toContain('required_without_all:content');
});
