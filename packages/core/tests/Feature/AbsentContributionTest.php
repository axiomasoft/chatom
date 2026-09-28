<?php

declare(strict_types=1);

use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Http\Requests\SendMessageRequest;
use Chatom\Plugins\LegacyRegistration;

it('rejects media-only input before content validation when the companion is absent', function (): void {
    expect(iterator_to_array(LegacyRegistration::messageContributions(app())))->toBe([]);
    $request = SendMessageRequest::create('/', 'POST', ['attachments' => [['type' => 'image', 'url' => 'token', 'size_bytes' => 1]]]);

    try {
        $request->rules();
        test()->fail('absent contribution must reject');
    } catch (MessageRejectedException $exception) {
        expect($exception->reason())->toBe('attachments_disabled');
    }
});
