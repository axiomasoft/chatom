<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Internal\Data\SendMessageInput;

/** A send command as the pipeline hands it to an application stage: through MessagePipeData only. */
function parentIdPipeData(?string $parentId): MessagePipeData
{
    $sender = new class implements Actor
    {
        public function getChatomId(): string
        {
            return '7';
        }

        public function getChatomName(): string
        {
            return 'seven';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };

    return new SendMessageInput(channelId: '10', sender: $sender, body: 'hello', parentId: $parentId);
}

it('declares parentId as a nullable string on the stage-facing contract', function (): void {
    $method = new ReflectionMethod(MessagePipeData::class, 'parentId');

    expect($method->getNumberOfParameters())->toBe(0)
        ->and((string) $method->getReturnType())->toBe('?string');
});

it('returns the parent id the send command carried, in the key shape of the space', function (string $parentId): void {
    expect(parentIdPipeData($parentId)->parentId())->toBe($parentId);
})->with([
    'bigint key' => ['42'],
    'ulid key' => ['01JBX7Q8Y9ZK3M4N5P6R7S8T9V'],
    'uuid7 key' => ['01929b8e-5a40-7c3d-9e12-0a1b2c3d4e5f'],
]);

it('returns null for a top-level message', function (): void {
    expect(parentIdPipeData(null)->parentId())->toBeNull();
});

it('keeps the parent on the enriched copies the pipeline carries forward', function (): void {
    $input = parentIdPipeData('42');

    expect($input)->toBeInstanceOf(SendMessageInput::class)
        ->and($input->with(body: 'normalised')->parentId())->toBe('42')
        ->and($input->withThreadRoot('40')->parentId())->toBe('42')
        ->and($input->parentId())->toBe($input->parentId);
});
