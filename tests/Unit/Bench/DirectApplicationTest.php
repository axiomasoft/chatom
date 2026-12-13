<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('configures the guarded direct database and encryption before package providers boot', function (): void {
    $root = dirname(__DIR__, 3);
    $code = 'require "vendor/autoload.php"; $app = Chatom\\Bench\\Direct\\DirectApplication::create(); $inspector = $app->make(Packman\\Plugins\\Contracts\\Registry\\PluginInspector::class); echo json_encode([config("database.default"), config("database.connections.bench.database"), strlen($app->make(Illuminate\\Contracts\\Encryption\\StringEncrypter::class)->encryptString("probe")), app()->bound(Chatom\\Messages\\Contracts\\Messages::class), $inspector->facetsOf(Chatom\\Poll\\PollPlugin::ID) !== null, $inspector->facetsOf(Chatom\\Webhooks\\WebhooksPlugin::ID) !== null, $inspector->facetsOf(Chatom\\Attachments\\AttachmentsPlugin::ID) !== null]);';
    $process = new Process([PHP_BINARY, '-r', $code], $root, ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:']);
    $process->run();
    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
    $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($facts[0])->toBe('bench')
        ->and($facts[1])->toBe(':memory:')
        ->and($facts[2])->toBeGreaterThan(0)
        ->and($facts[3])->toBeTrue()
        ->and($facts[4])->toBeTrue()
        ->and($facts[5])->toBeTrue()
        ->and($facts[6])->toBeTrue();
});
