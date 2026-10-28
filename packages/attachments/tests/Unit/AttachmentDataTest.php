<?php

declare(strict_types=1);

use Chatom\Attachments\Data\AttachmentData;
use Chatom\Storage\Enums\MediaKind;

it('copies attachment metadata without retaining nested references', function (): void {
    $width = 32;
    $nested = ['width' => &$width, 'samples' => [1, null, true, 0.5]];
    $metadata = ['image' => &$nested];
    $attachment = new AttachmentData(MediaKind::Image, 'https://chatom.test/image', 123, meta: $metadata);
    $from = AttachmentData::from(['type' => MediaKind::Image, 'url' => 'https://chatom.test/image', 'size_bytes' => 123, 'meta' => $metadata]);

    $width = 64;
    $nested['samples'][] = 2;

    expect($attachment->meta)->toBe(['image' => ['width' => 32, 'samples' => [1, null, true, 0.5]]])
        ->and($from->meta)->toBe($attachment->meta)
        ->and(fn () => $attachment->meta['image']['width'] = 96)->toThrow(Error::class)
        ->and((new AttachmentData(MediaKind::Image, 'url', 0))->meta)->toBe([]);
});

it('rejects non-JSON attachment metadata at either construction entry point', function (array $metadata): void {
    expect(fn () => new AttachmentData(MediaKind::Image, 'url', 0, meta: $metadata))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => AttachmentData::from(['type' => MediaKind::Image, 'url' => 'url', 'size_bytes' => 0, 'meta' => $metadata]))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'mutable child' => [['child' => new ArrayObject]],
    'nested object' => [['nested' => [['child' => new stdClass]]]],
    'nonfinite number' => [['number' => INF]],
    'not a number' => [['number' => NAN]],
    'invalid UTF-8 value' => [['text' => "\xFF"]],
    'invalid UTF-8 key' => [["\xFF" => 1]],
    'invalid nested UTF-8 key' => [['nested' => ["\xFF" => 1]]],
]);

it('preserves rejection of list-shaped metadata at both entry points', function (): void {
    expect(fn () => new AttachmentData(MediaKind::Image, 'url', 0, meta: [1, 2]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => AttachmentData::from(['type' => MediaKind::Image, 'url' => 'url', 'size_bytes' => 0, 'meta' => [1, 2]]))
        ->toThrow(TypeError::class);
});

it('bounds cyclic and deeply nested attachment metadata', function (): void {
    $cycle = [];
    $cycle['self'] = &$cycle;
    $deep = 1;
    for ($depth = 0; $depth < 66; $depth++) {
        $deep = ['nested' => $deep];
    }

    expect(fn () => new AttachmentData(MediaKind::Image, 'url', 0, meta: $cycle))
        ->toThrow(InvalidArgumentException::class, 'nesting limit')
        ->and(fn () => new AttachmentData(MediaKind::Image, 'url', 0, meta: ['deep' => $deep]))
        ->toThrow(InvalidArgumentException::class, 'nesting limit');
});
