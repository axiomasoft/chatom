<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Drivers\FlysystemStorageDriver;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Composer\InstalledVersions;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 3).'/vendor/autoload.php';

[$script, $scenario, $availability, $directory] = $argv;
$denied = $availability === 'unavailable';
$app = new Container;
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config', new Repository(['filesystems' => ['default' => 'proof', 'disks' => ['proof' => [
    'driver' => 'local', 'root' => $directory, 'url' => 'https://storage.invalid',
]]]]));

// Construct the manager before denial; the product's lazy disk resolution must
// actually reach the adapter. No Testbench app, vendor copy or network is used.
if ($scenario === 'filesystem') {
    $app->instance('filesystem', new FilesystemManager($app));
}
[$dependency, $symbol, $caller, $expected] = match ($scenario) {
    'filesystem' => ['illuminate/filesystem', 'Illuminate\\Filesystem\\FilesystemAdapter', FlysystemStorageDriver::class, 'https://storage.invalid/chatom/proof.txt'],
    'core bus' => ['illuminate/bus', 'Illuminate\\Bus\\Queueable', 'Chatom\\Authorization\\Internal\\Jobs\\ReauthorizeScopedWork', 'proof'],
    'webhook bus' => ['illuminate/bus', 'Illuminate\\Bus\\Queueable', 'Chatom\\Webhooks\\Internal\\Jobs\\DeliverWebhook', 'proof'],
    'webhook queue' => ['illuminate/queue', 'Illuminate\\Queue\\InteractsWithQueue', 'Chatom\\Webhooks\\Internal\\Jobs\\DeliverWebhook', 1],
    'console attribute' => ['symfony/console', 'Symfony\\Component\\Console\\Attribute\\AsCommand', 'Chatom\\Configuration\\Internal\\Console\\ClearDefinitionsCommand', 'chatom:clear'],
    'curl' => ['ext-curl', 'CURLOPT_RESOLVE', 'Chatom\\Webhooks\\Internal\\Services\\WebhookHttpClient', ['hook.invalid:443:203.0.113.10']],
};
$failure = $scenario === 'curl' ? 'CURLOPT_RESOLVE' : 'Controlled unavailable '.$dependency;

if ($denied && $scenario !== 'curl') {
    if (class_exists($symbol, false) || trait_exists($symbol, false)) {
        throw new RuntimeException('Probe error: denied dependency was already loaded');
    }
    spl_autoload_register(static function (string $class) use ($symbol, $failure): void {
        if ($class === $symbol) {
            throw new RuntimeException($failure);
        }
    }, true, true);
}
$receipt = ['scenario' => $scenario, 'available' => ! $denied, 'expected' => $expected,
    'expected_failure' => $failure, 'assertions' => 0, 'dependency' => $dependency, 'caller' => $caller];

// Trait composition errors became catchable in PHP 8.5. Keep these production
// dependency probes outside the receipt catch so refusal is a native process
// failure on every supported interpreter, rather than a successful JSON receipt.
if (in_array($scenario, ['core bus', 'webhook bus', 'webhook queue'], true)) {
    $job = (new ReflectionClass($caller))->newInstanceWithoutConstructor();
    $traitResult = $scenario === 'webhook queue' ? $job->attempts() : $job->onQueue('proof')->queue;
}

try {
    $result = match ($scenario) {
        'filesystem' => (new FlysystemStorageDriver(new AttachmentSettings('proof', [], [], false)))->locator('chatom/proof.txt'),
        'core bus', 'webhook bus', 'webhook queue' => $traitResult,
        'console attribute' => (new ReflectionClass($caller))->getAttributes($symbol)[0]->newInstance()->name,
        'curl' => (static function () use ($caller, $app): array {
            if (extension_loaded('curl') !== ($GLOBALS['availability'] === 'available')) {
                throw new RuntimeException('Probe error: curl extension isolation failed');
            }
            $app->instance(WebhookDeliveryPolicy::class, new WebhookDeliveryPolicy(2, 30, 3, [1], 3, 1, 60, 60, 0, 1024));
            $factory = new Factory;
            Http::swap($factory);
            $pins = [];
            $factory->fake(static function ($request, array $options) use ($factory, &$pins) {
                $pins = $options['curl'][CURLOPT_RESOLVE] ?? [];

                if (($options['proxy'] ?? null) !== '') {
                    throw new RuntimeException('Probe error: webhook delivery followed an ambient proxy');
                }

                return $factory->response('', 204);
            });
            $job = (new ReflectionClass($caller))->newInstanceWithoutConstructor();
            $response = (new ReflectionMethod($caller, 'post'))->invoke($job, '{}', [], 'https://hook.invalid/probe', 'hook.invalid', 443, '203.0.113.10');

            if ($response->status() !== 204) {
                throw new RuntimeException('Probe error: fake response was not used');
            }

            return $pins;
        })(),
    };

    if ($denied || $result !== $expected) {
        throw new RuntimeException('Probe error: dependency necessity did not match expected behavior');
    }
    $receipt['result'] = $result;
    $receipt['assertions'] = 2;
} catch (Throwable $error) {
    $diagnostic = $error->getMessage();
    for ($previous = $error->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
        $diagnostic .= '\n'.$previous->getMessage();
    }

    if (! $denied || ! str_contains($diagnostic, $failure)) {
        throw $error;
    }
    $receipt['native_diagnostic'] = $diagnostic;
    $receipt['diagnostic'] = $scenario === 'console attribute' ? $failure : $diagnostic;
    $receipt['assertions'] = 2;
}

if (! str_starts_with($dependency, 'ext-')) {
    $receipt['installed_or_replaced'] = InstalledVersions::isInstalled($dependency);

    if (! $receipt['installed_or_replaced']) {
        throw new RuntimeException('Probe error: dependency was not installed/replaced');
    }
    $receipt['assertions']++;
}
echo json_encode($receipt, JSON_THROW_ON_ERROR)."\n";
