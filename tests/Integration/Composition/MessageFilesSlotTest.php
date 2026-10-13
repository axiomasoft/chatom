<?php

declare(strict_types=1);

use Acme\A\APlugin;
use Acme\A\FileSource;
use Acme\B\BPlugin;
use Chatom\Attachments\Models\Attachment;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Storage\Contracts\MessageFileSource;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Tests\Fixtures\Files\MessageRows;
use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../../Unit/Plugins/Support/plugins.php';

/**
 * O2.1 part 2 (D2, D10): the files of a message are core vocabulary (MediaKind, FileReference, MessageFileSource,
 * Capability::Attachments); the attachments module is one provider of them, registered through the registrar.
 * The acme provider replaces it in MessageFilesAcmeProviderTest, the missing provider is MessageFilesAbsentTest.
 */
uses(RefreshDatabase::class);

beforeEach(fn () => FixturePlugin::reset());

it('hands the files of a page of messages to MessageView::$attachments from the built-in provider with one call', function (): void {
    $first = MessageRows::message();
    $second = MessageRows::message('dddddddd-dddd-7ddd-dddd-dddddddddddd');

    foreach ([[$first, 'image', 'a.png'], [$first, 'voice', 'b.ogg'], [$second, 'document', 'c.pdf']] as [$message, $type, $name]) {
        Attachment::query()->create([
            'message_id' => $message->getKey(), 'channel_id' => $message->channel_id, 'type' => $type,
            'url' => "https://files.example/{$name}", 'size_bytes' => 10, 'name' => $name,
        ]);
    }

    $source = app(PluginContributions::class)->messageFileSource();
    $space = app(SpaceDefinitions::class)->default();
    $views = app(MessageViewMapper::class)->mapMany([$first->refresh(), $second->refresh()], $space);

    expect($source)->toBeInstanceOf(MessageFileSource::class)
        ->and($views[$first->getKey()]->attachments)->toHaveCount(2)
        ->and($views[$first->getKey()]->attachments[0]->kind)->toBe(MediaKind::Image)
        ->and($views[$first->getKey()]->attachments[0]->index)->toBe(0)
        ->and($views[$first->getKey()]->attachments[1]->kind)->toBe(MediaKind::Voice)
        ->and($views[$first->getKey()]->attachments[1]->index)->toBe(1)
        ->and($views[$second->getKey()]->attachments[0]->name)->toBe('c.pdf');
});

it('shows a message without files as an empty list while the capability is on', function (): void {
    $message = MessageRows::message();

    $view = app(MessageViewMapper::class)->map($message, app(SpaceDefinitions::class)->default());

    expect($view->attachments)->toBe([]);
});

it('keeps the wire keys type, url, size_bytes, name, meta and adds index', function (): void {
    $message = MessageRows::message();
    Attachment::query()->create([
        'message_id' => $message->getKey(), 'channel_id' => $message->channel_id, 'type' => 'image',
        'url' => 'https://files.example/a.png', 'size_bytes' => 10, 'name' => 'a.png', 'meta' => ['width' => 2],
    ]);

    $view = app(MessageViewMapper::class)->map($message->refresh(), app(SpaceDefinitions::class)->default());

    expect($view->attachments[0]->toArray())->toBe([
        'type' => 'image', 'url' => 'https://files.example/a.png', 'size_bytes' => 10, 'name' => 'a.png', 'meta' => ['width' => 2], 'index' => 0,
    ]);
});

it('accepts at most one provider of message files: the second is a compile error, the last never wins', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), static fn (PluginRegistrar $registrar) => $registrar->messageFiles(FileSource::class));
    $b = BPlugin::define(new PluginManifest('acme.b', 'acme/b'), static fn (PluginRegistrar $registrar) => $registrar->messageFiles(Acme\B\FileSource::class));

    expect(fn () => (new PluginGraphCompiler)->compile([$a, $b], [], 'fixture'))->toThrow(InvalidPluginGraphException::class, 'message file provider');
    expect((new PluginGraphCompiler)->compile([$a], [], 'fixture')->messageFiles)->toBe(FileSource::class);
});

it('refuses two providers of message files registered by the same plugin', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), static fn (PluginRegistrar $registrar) => $registrar
        ->messageFiles(FileSource::class)
        ->messageFiles(Acme\B\FileSource::class));

    expect(fn () => (new PluginGraphCompiler)->compile([$a], [], 'fixture'))->toThrow(InvalidPluginGraphException::class, 'message file provider');
});

it('rejects a provider class that is not a MessageFileSource', function (): void {
    $a = APlugin::define(new PluginManifest('acme.a', 'acme/a'), static fn (PluginRegistrar $registrar) => $registrar->messageFiles(stdClass::class));

    expect(fn () => (new PluginGraphCompiler)->compile([$a], [], 'fixture'))->toThrow(InvalidPluginGraphException::class);
});
