<?php

declare(strict_types=1);

use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Capabilities\Exceptions\CapabilityAbsentException;
use Chatom\Messages\Internal\Http\Requests\SendMessageRequest;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Files\MessageRows;
use Chatom\Tests\Fixtures\Files\WithoutAttachmentsPlugin;
use Illuminate\Foundation\Testing\RefreshDatabase;

/** No provider of message files: reading stays safe, writing files is a capability error. */
uses(RefreshDatabase::class, WithoutAttachmentsPlugin::class);

it('has no provider and an absent attachments capability', function (): void {
    expect(app(PluginContributions::class)->messageFileSource())->toBeNull()
        ->and(app(Capabilities::class)->enabled(SpaceId::from('default'), Capability::Attachments))->toBeFalse();
});

it('reads a message with no files field and no failure', function (): void {
    $view = app(MessageViewMapper::class)->map(MessageRows::message(), app(SpaceDefinitions::class)->default());

    expect($view->attachments)->toBeNull();
});

it('refuses a message with attachments with the capability error, not an unknown-field 422', function (): void {
    $request = SendMessageRequest::create('/', 'POST', ['body' => 'hi', 'attachments' => [['type' => 'image', 'url' => 'token', 'size_bytes' => 1]]]);
    $request->setContainer(app())->setRedirector(app('redirect'));

    try {
        $request->validateResolved();
        $thrown = null;
    } catch (CapabilityAbsentException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(CapabilityAbsentException::class)
        ->and($thrown->capability)->toBe(Capability::Attachments)
        ->and($thrown->state)->toBe(CapabilityState::Absent);
});
