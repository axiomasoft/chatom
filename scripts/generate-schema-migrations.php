<?php

// Goes to scripts/generate-schema-migrations.php. Writes the thin migration files of the DEFAULT space into
// the package that owns each schema component; --check exits 1 when a file is missing, stale or orphaned.
//
//   php scripts/generate-schema-migrations.php [--check]
//
// Output per package: "<package>: N files (written|ok)" and a final "total: N files". A component that does not apply to
// the default space (forum) gets no files here — chatom:schema:sync writes them into the application.

declare(strict_types=1);

use Chatom\Attachments\Internal\Schema\AttachmentsSchemaComponent;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Components\RegistrySchemaComponent;
use Chatom\Schema\Internal\Data\PlannedStep;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Chatom\Schema\Internal\Services\SchemaNames;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);

/** Package => components it registers (append when a package adds a component). */
$packages = [
    'core' => [CoreSchemaComponent::class, AuditSchemaComponent::class, RegistrySchemaComponent::class],
    'attachments' => [AttachmentsSchemaComponent::class],
    'webhooks' => [WebhooksSchemaComponent::class],
    'poll' => [PollSchemaComponent::class],
];

// Only the space id and the default flag matter for the file content and for appliesTo() of these components.
$default = new SchemaSpace('default', true, 'default', '', IdStrategy::Uuid7, 'chatom');
$failed = false;
$total = 0;

$databases = OwnersCatalogue::fromRoot($root)->directories('database');

foreach ($packages as $package => $classes) {
    // The database path the ownership catalogue declares for the unit (it moves with the module).
    $dir = ($databases[$package] ?? throw new RuntimeException("Unit [{$package}] declares no database path.")).'/migrations';
    $expected = [];

    foreach ($classes as $class) {
        if (! class_exists($class)) {
            continue; // component has no schema steps yet
        }

        /** @var SchemaComponent $component */
        $component = new $class;

        if (! $component->appliesTo($default)) {
            continue;
        }

        foreach ($component->steps() as $stepId => $stepClass) {
            $step = new PlannedStep('default', $component->id(), $stepId, $stepClass, SchemaNames::migration('default', $component->id(), $stepId));
            $expected["{$dir}/{$step->migration}.php"] = SchemaMigrationFiles::render($step);
        }
    }

    $present = glob("{$dir}/*_chatom_default_*.php") ?: [];
    $stale = array_diff($present, array_keys($expected));
    $changed = 0;

    foreach ($expected as $path => $content) {
        if (is_file($path) && file_get_contents($path) === $content) {
            continue;
        }

        $changed++;

        if (! $check) {
            @mkdir($dir, 0777, true);
            file_put_contents($path, $content);
        }
    }

    foreach ($stale as $path) {
        echo "stale: {$path}\n";
    }

    $failed = $failed || ($check && ($changed > 0 || $stale !== []));
    $total += count($expected);
    echo "{$package}: ".count($expected).' files ('.($changed === 0 ? 'ok' : ($check ? "{$changed} out of date" : "{$changed} written")).")\n";
}

echo "total: {$total} files\n";
exit($failed ? 1 : 0);
