<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Tests\TestCase;

uses(TestCase::class);

it('gives every logical table exactly one owning schema component', function (): void {
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/Schema/logical-ownership.json'), true, flags: JSON_THROW_ON_ERROR)['tables'];
    $owners = [];
    $shared = [];

    foreach ($this->app->make(RuntimeDefinitions::class)->compiledSchema->components as $component => $definition) {
        foreach ($definition['tables'] as $table) {
            if (isset($owners[$table])) {
                $shared[] = "{$table}: {$owners[$table]}, {$component}";
            }
            $owners[$table] = $component;
        }
    }
    ksort($owners);

    expect($shared)->toBe([])
        ->and($owners)->toBe($fixture);
});
