<?php

declare(strict_types=1);

use Chatom\Telemetry\Internal\Services\Redactor;

it('redacts nested bodies, secrets, tokens, URLs, fingerprints and viewer projections', function (): void {
    $hostile = [
        'correlation_id' => 'op-1',
        'operation' => 'message.send',
        'nested' => [
            'body' => 'private text',
            'document' => ['type' => 'doc', 'content' => []],
            'token' => 'Bearer abc',
            'signing_secret' => 'sk_live_123',
            'url' => 'https://user:pass@hooks.test/path',
            'fingerprint' => 'deadbeef',
            'viewer' => ['last_read_position' => 4],
            'note' => 'moderator free text',
            'client_message_id' => 'client-key',
        ],
        'exception' => [
            'exception_message' => 'POST https://hooks.test failed with secret=abc',
            'authorization' => 'Bearer xyz',
        ],
        'safe' => 'created',
        'header' => 'Bearer leaked',
        'password_hash' => 'should-go',
    ];

    $redacted = Redactor::fields($hostile);
    $encoded = json_encode($redacted);

    expect($redacted['correlation_id'])->toBe('op-1')
        ->and($redacted['operation'])->toBe('message.send')
        ->and($redacted['safe'])->toBe('created')
        ->and($redacted['nested']['body'])->toBe('[redacted]')
        ->and($redacted['nested']['document'])->toBe('[redacted]')
        ->and($redacted['nested']['token'])->toBe('[redacted]')
        ->and($redacted['nested']['signing_secret'])->toBe('[redacted]')
        ->and($redacted['nested']['url'])->toBe('[redacted]')
        ->and($redacted['nested']['fingerprint'])->toBe('[redacted]')
        ->and($redacted['nested']['viewer'])->toBe('[redacted]')
        ->and($redacted['nested']['note'])->toBe('[redacted]')
        ->and($redacted['exception']['authorization'])->toBe('[redacted]')
        ->and($redacted['header'])->toBe('[redacted]')
        ->and($redacted['password_hash'])->toBe('[redacted]')
        ->and($encoded)->not->toContain('private text')
        ->and($encoded)->not->toContain('sk_live_123')
        ->and($encoded)->not->toContain('user:pass')
        ->and($encoded)->not->toContain('client-key')
        ->and($encoded)->not->toContain('moderator free text');
});
