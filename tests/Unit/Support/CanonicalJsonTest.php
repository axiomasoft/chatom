<?php

declare(strict_types=1);

use Chatom\Support\Internal\CanonicalJson;

it('sorts object keys at every depth and keeps list order', function (): void {
    $stored = ['type' => 'doc', 'content' => [['attrs' => ['version' => 2, 'ext' => 'acme.badge'], 'type' => 'extension'], ['type' => 'text']]];
    $sent = ['content' => [['type' => 'extension', 'attrs' => ['ext' => 'acme.badge', 'version' => 2]], ['type' => 'text']], 'type' => 'doc'];

    expect(CanonicalJson::of($stored))->toBe(CanonicalJson::of($sent))
        ->and(CanonicalJson::of(['b' => 1, 'a' => [3, 1]]))->toBe(['a' => [3, 1], 'b' => 1])
        ->and(CanonicalJson::of([['type' => 'a'], ['type' => 'b']]))->not->toBe(CanonicalJson::of([['type' => 'b'], ['type' => 'a']]));
});
