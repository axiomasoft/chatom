<?php

declare(strict_types=1);

use Acme\A\APlugin;
use Acme\B\BPlugin;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Storage\Internal\MediaProbes;
use Chatom\Tests\Fixtures\Files\RecordingMediaProbe;
use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;
use Chatom\VoiceMessage\Testing\FakeMediaProbe;
use Illuminate\Http\UploadedFile;

require_once __DIR__.'/../../Unit/Plugins/Support/plugins.php';

/**
 * O2.1 part 2 (F02, F31): a probe is registered per MediaKind through the registrar. Core calls it only for its kind,
 * a second probe of a kind is a compile error, a host probe works without the voice-message module.
 */
beforeEach(function (): void {
    FixturePlugin::reset();
    RecordingMediaProbe::$kinds = [];
});

it('calls the probe of a kind only for uploads of that kind', function (): void {
    $probes = new MediaProbes(app(), [MediaKind::Voice->value => RecordingMediaProbe::class]);
    $file = UploadedFile::fake()->create('note.ogg', 1, 'audio/ogg');

    $image = $probes->probe($file, MediaKind::Image);
    $recorded = $probes->probe($file, MediaKind::Voice);

    expect(RecordingMediaProbe::$kinds)->toBe(['voice'])
        ->and($image->facts)->toBe([])
        ->and($recorded->facts)->toBe(['probed_by' => 'recording']);
});

it('refuses a second probe of the same kind at compile time: the last never wins', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), static fn (PluginRegistrar $registrar) => $registrar->mediaProbe(MediaKind::Voice, RecordingMediaProbe::class));
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b'), static fn (PluginRegistrar $registrar) => $registrar->mediaProbe(MediaKind::Voice, FakeMediaProbe::class));

    expect(fn () => (new PluginGraphCompiler)->compile([$a, $b], [], 'fixture'))->toThrow(InvalidPluginGraphException::class, 'media probe');
});

it('refuses two probes of one kind registered by the same plugin', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), static fn (PluginRegistrar $registrar) => $registrar
        ->mediaProbe(MediaKind::Voice, RecordingMediaProbe::class)
        ->mediaProbe(MediaKind::Voice, FakeMediaProbe::class));

    expect(fn () => (new PluginGraphCompiler)->compile([$a], [], 'fixture'))->toThrow(InvalidPluginGraphException::class, 'media probe');
});

it('lets a host register a probe for another kind without the voice-message module', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), static fn (PluginRegistrar $registrar) => $registrar->mediaProbe(MediaKind::Image, RecordingMediaProbe::class));
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b'), static fn (PluginRegistrar $registrar) => $registrar->mediaProbe(MediaKind::Voice, FakeMediaProbe::class));

    $graph = (new PluginGraphCompiler)->compile([$a, $b], [], 'fixture');
    $probes = new MediaProbes(app(), $graph->mediaProbes);

    expect($graph->mediaProbes)->toBe(['image' => RecordingMediaProbe::class, 'voice' => FakeMediaProbe::class])
        ->and($probes->has(MediaKind::Image))->toBeTrue()
        ->and($probes->has(MediaKind::Document))->toBeFalse()
        ->and($probes->probe(UploadedFile::fake()->image('a.png'), MediaKind::Image)->facts)->toBe(['probed_by' => 'recording'])
        ->and($probes->probe(UploadedFile::fake()->create('a.pdf', 1), MediaKind::Document)->facts)->toBe([]);
});

it('rejects a probe class that is not a MediaProbe and an unknown kind', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), static fn (PluginRegistrar $registrar) => $registrar->mediaProbe(MediaKind::Voice, stdClass::class));

    expect(fn () => (new PluginGraphCompiler)->compile([$a], [], 'fixture'))->toThrow(InvalidPluginGraphException::class);
});

it('gives a consumer the fake probe of the voice-message module from its Testing namespace', function (): void {
    $probe = new FakeMediaProbe;
    $file = UploadedFile::fake()->create('note.ogg', 1, 'audio/ogg');

    expect($probe)->toBeInstanceOf(MediaProbe::class)
        ->and($probe->probe($file, MediaKind::Voice, new MediaProbeResult)->facts['duration_ms'])->toBe(FakeMediaProbe::DURATION_MS)
        ->and($probe->probe($file, MediaKind::Image, new MediaProbeResult(['width' => 1]))->facts)->toBe(['width' => 1]);
});
