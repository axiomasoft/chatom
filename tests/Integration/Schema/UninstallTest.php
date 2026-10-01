<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Schema\AttachmentsSchemaComponent;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Chatom\Tests\Support\Schema\SchemaDump;
use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->directory = Harness::boot($this->app);
    Harness::migrate($this->directory);
});

afterEach(function (): void {
    Harness::shutdown($this->directory);
    Harness::resetApplication();
});

it('refuses to uninstall a component an applied component depends on', function (): void {
    [$code, $output] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'core', '--force' => true]);

    expect($code)->toBe(1)->and($output)->toContain('depends on [core]')->and(Schema::hasTable('sales_fixture'))->toBeTrue();
});

it('refuses without --force when the run is not interactive', function (): void {
    [$code, $output] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'notes', '--no-interaction' => true]);

    expect($code)->toBe(1)->and($output)->toContain('pass --force')->and(Schema::hasTable('sales_notes'))->toBeTrue();
});

it('drops only the tables of the component and forgets its journal rows', function (): void {
    [$code] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'rich', '--force' => true]);

    expect($code)->toBe(0)
        ->and(Schema::hasTable('sales_rich'))->toBeFalse()
        ->and(Schema::hasTable('sales_fixture'))->toBeTrue()
        ->and(DB::table('migrations')->where('migration', 'like', '%_chatom_sales_rich_%')->count())->toBe(0)
        ->and(DB::table('migrations')->where('migration', 'like', '%_chatom_sales_core_%')->count())->toBe(2);
});

it('uninstalls the core last: its steps go down in reverse order once no dependent is applied', function (): void {
    Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'notes', '--force' => true]);
    Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'rich', '--force' => true]);
    Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'broken', '--force' => true]);
    [$code] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'core', '--force' => true]);

    expect($code)->toBe(0)
        ->and(Schema::hasTable('sales_fixture'))->toBeFalse()
        ->and(Schema::hasTable('sales_space_state'))->toBeFalse()
        ->and(DB::table('migrations')->where('migration', 'like', '%_chatom_sales_%')->count())->toBe(0);
});

it('succeeds with nothing to do for a component without applied steps', function (): void {
    Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'rich', '--force' => true]);
    [$code, $output] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'rich', '--force' => true]);

    expect($code)->toBe(0)->and($output)->toContain('no applied steps');
});

it('removes the tables of a real component without leftovers and restores them with the next migrate', function (string $component, string $space): void {
    Harness::shutdown($this->directory);
    $this->directory = Harness::boot($this->app, [
        new CoreSchemaComponent, new AttachmentsSchemaComponent, new WebhooksSchemaComponent, new PollSchemaComponent, new ForumSchemaComponent('tforum'),
    ], ['sales', 'tforum']);
    Harness::migrate($this->directory);

    $schema = app(CompiledSchema::class);
    $tables = array_map(static fn (string $logical): string => $schema->space($space)->table($logical), $schema->components[$component]['tables']);
    $before = SchemaDump::normalize(DB::connection('testing'), $space.'_');

    [$code] = Harness::command('chatom:schema:uninstall', ['--space' => $space, '--component' => $component, '--force' => true]);

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }

    expect($code)->toBe(0)
        ->and(DB::table('migrations')->where('migration', 'like', "%_chatom_{$space}_{$component}_%")->count())->toBe(0)
        ->and(Schema::hasTable($space.'_channels'))->toBeTrue();

    Harness::migrate($this->directory);

    expect(SchemaDump::normalize(DB::connection('testing'), $space.'_'))->toBe($before);
})->with([
    'poll' => ['poll', 'sales'],
    'webhooks' => ['webhooks', 'sales'],
    'attachments' => ['attachments', 'sales'],
    'forum' => ['forum', 'tforum'],
]);

it('removes the audit table of the default space and restores it with the next migrate', function (): void {
    Harness::shutdown($this->directory);
    Harness::migrateApplication();
    $schema = app(CompiledSchema::class);
    $table = $schema->space('default')->table('audit_records');

    [$code] = Harness::command('chatom:schema:uninstall', ['--space' => 'default', '--component' => 'audit', '--force' => true]);

    expect($code)->toBe(0)->and(Schema::hasTable($table))->toBeFalse()
        ->and(DB::table('migrations')->where('migration', 'like', '%_chatom_default_audit_%')->count())->toBe(0);

    Artisan::call('migrate');

    expect(Schema::hasTable($table))->toBeTrue();
});

it('refuses to uninstall the core while a real dependent component is applied', function (): void {
    Harness::shutdown($this->directory);
    $this->directory = Harness::boot($this->app, [new CoreSchemaComponent, new PollSchemaComponent]);
    Harness::migrate($this->directory);

    [$code, $output] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'core', '--force' => true]);

    expect($code)->toBe(1)->and($output)->toContain('depends on [core]')->and(Schema::hasTable('sales_channels'))->toBeTrue();
});
