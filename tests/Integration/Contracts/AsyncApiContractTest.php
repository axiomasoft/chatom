<?php

declare(strict_types=1);

use Chatom\Events\Enums\EventAudience;
use Chatom\Events\EventFamilyRegistry;

pest()->group('database-free');

it('projects each compiled family onto its Echo audience and eligible webhook channel', function (): void {
    $document = json_decode((string) file_get_contents(__DIR__.'/../../../docs/reference/contracts/asyncapi.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($document['asyncapi'])->toBe('3.0.0');

    foreach ($this->app->make(EventFamilyRegistry::class)->all() as $family) {
        $key = str_replace('.', '_', $family->type());

        if ($family->audience === EventAudience::Process) {
            expect($document['components']['messages'])->not->toHaveKey($key)
                ->and($document['channels'])->not->toHaveKey('process')
                ->and($document['channels']['webhook']['messages'])->not->toHaveKey($key.'_webhook');

            continue;
        }
        $message = $document['components']['messages'][$key];
        expect($document['channels'][$family->audience->value]['messages'][$key]['$ref'])->toBe('#/components/messages/'.$key)
            ->and($message['payload']['schema']['properties']['type']['const'])->toBe($family->type())
            ->and($message['payload']['schema']['properties']['dataschema']['const'])->toBe($family->dataschema())
            ->and($message)->not->toHaveKey('headers');

        if ($family->shared()) {
            $webhook = $document['components']['messages'][$key.'_webhook'];
            expect($document['channels']['webhook']['messages'][$key.'_webhook']['$ref'])->toBe('#/components/messages/'.$key.'_webhook')
                ->and($webhook['headers']['required'])->toBe(['webhook-id', 'webhook-timestamp', 'webhook-signature']);
        } else {
            expect($document['channels']['webhook']['messages'])->not->toHaveKey($key.'_webhook');
        }
    }

    expect($document['operations']['receiveWebhook']['action'])->toBe('receive')
        ->and($document['operations']['receiveWebhook']['bindings']['http']['method'])->toBe('POST');
});
