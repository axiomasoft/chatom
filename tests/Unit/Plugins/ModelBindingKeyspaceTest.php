<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Attachments\Internal\Models\DefaultAttachment;
use Chatom\Attachments\Models\Attachment;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Internal\Services\CompiledSections;
use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Tests\Unit\Plugins\Identity\Entity;
use Chatom\Tests\Unit\Plugins\Identity\OtherEntity;
use Chatom\Tests\Unit\Plugins\Identity\OtherPlugin;
use Chatom\Tests\Unit\Plugins\Identity\OwnerPlugin;
use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;

require_once __DIR__.'/Support/plugins.php';
require_once __DIR__.'/Support/identities.php';

beforeEach(fn () => FixturePlugin::reset());

it('rejects the shared model binding key in both families orders owners and values', function (bool $reverse, bool $sameOwner, bool $sameValue): void {
    $model = static fn (PluginRegistrar $r) => $r->model('widget', Entity::class);
    $entity = static fn (PluginRegistrar $r) => $r->spaceEntity('widget', 'Widget', $sameValue ? Entity::class : OtherEntity::class);
    [$first, $second] = $reverse ? [$entity, $model] : [$model, $entity];
    $a = OwnerPlugin::define(new PluginManifest('fixture.identity'), static function (PluginRegistrar $r) use ($first, $second, $sameOwner): void {
        $first($r);

        if ($sameOwner) {
            $second($r);
        }
    });
    $b = OtherPlugin::define(new PluginManifest('other.identity'), $sameOwner ? null : $second);
    foreach ([[$a, $b], [$b, $a]] as $plugins) {
        expect(fn () => (new PluginGraphCompiler)->compile($plugins))->toThrow(function (InvalidPluginGraphException $e) use ($sameOwner): void {
            expect($e->getMessage())->toContain('PLUGIN_DUPLICATE_CONTRIBUTION model binding widget', '::spaceEntity[', '::model[', 'fixture.identity');

            if (! $sameOwner) {
                expect($e->getMessage())->toContain('other.identity');
            }
        });
    }
})->with([false, true])->with([false, true])->with([false, true]);

it('owns table suffixes separately even when entity keys differ', function (bool $sameOwner): void {
    $a = OwnerPlugin::define(new PluginManifest('fixture.identity'), static function (PluginRegistrar $r) use ($sameOwner): void {
        $r->spaceEntity('one', 'Widget', Entity::class);

        if ($sameOwner) {
            $r->spaceEntity('two', 'Widget', OtherEntity::class);
        }
    });
    $b = OtherPlugin::define(new PluginManifest('other.identity'), $sameOwner ? null : static fn (PluginRegistrar $r) => $r->spaceEntity('two', 'Widget', OtherEntity::class));
    expect(fn () => (new PluginGraphCompiler)->compile([$b, $a]))->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION table suffix Widget');
})->with([false, true]);

it('preserves attachment runtime default scaffold base and explicit host model precedence', function (): void {
    $graph = (new PluginGraphCompiler)->compile([AttachmentsPlugin::class]);
    expect($graph->models['attachment'])->toBe(DefaultAttachment::class)
        ->and($graph->spaceEntities['attachment'])->toBe(['Attachment', Attachment::class]);
    $host = new StorageSettings(tables: [], models: ['attachment' => Entity::class]);
    $sections = new CompiledSections([StorageSettings::class => $host], [], []);
    $compiled = ConfigurationCompiler::withPluginContributions($sections, $graph);
    expect($compiled->get(StorageSettings::class)->models['attachment'])->toBe(Entity::class);
});

it('reserves core model bindings and actual scaffold suffixes', function (bool $suffix): void {
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static function (PluginRegistrar $r) use ($suffix): void {
        if ($suffix) {
            $r->spaceEntity('widget', 'Member', Entity::class);
        } else {
            $r->model('message', Entity::class);
        }
    });
    expect(fn () => (new PluginGraphCompiler)->compile([$plugin]))->toThrow(InvalidPluginGraphException::class,
        $suffix ? 'table suffix Member (core, fixture.identity)' : 'model binding message (core, fixture.identity)');
})->with([false, true]);
