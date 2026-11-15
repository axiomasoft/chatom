<?php

declare(strict_types=1);

use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use GuzzleHttp\ProxySelection;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;

require_once dirname(__DIR__, 3).'/packages/webhooks/src/Internal/Settings/WebhookDeliveryPolicy.php';
require_once dirname(__DIR__, 3).'/packages/webhooks/src/Internal/Jobs/DeliverWebhook.php';

it('does not let an ambient forward proxy replace the pinned webhook address', function (): void {
    $app = new Container;
    Container::setInstance($app);
    Facade::setFacadeApplication($app);
    $app->instance(WebhookDeliveryPolicy::class, new WebhookDeliveryPolicy(2, 30, 3, [1], 3, 1, 60, 60, 0, 1024));
    $factory = new Factory;
    Http::swap($factory);

    $options = [];
    $factory->fake(function ($request, array $recorded) use ($factory, &$options) {
        $options = $recorded;

        return $factory->response('', 204);
    });

    try {
        $job = (new ReflectionClass(DeliverWebhook::class))->newInstanceWithoutConstructor();
        $response = (new ReflectionMethod(DeliverWebhook::class, 'post'))->invoke(
            $job,
            '{}',
            [],
            'https://hook.invalid/probe',
            'hook.invalid',
            443,
            '203.0.113.10',
        );
    } finally {
        Container::setInstance(null);
        Facade::setFacadeApplication(null);
    }

    expect($response->status())->toBe(204)
        ->and($options['proxy'] ?? null)->toBe('')
        ->and($options['allow_redirects'] ?? null)->toBeFalse()
        ->and($options['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['hook.invalid:443:203.0.113.10'])
        ->and(ProxySelection::proxy('')->shouldDisableProxy())->toBeTrue();
});
