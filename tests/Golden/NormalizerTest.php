<?php

declare(strict_types=1);

use Chatom\Tests\Golden\Support\GoldenNormalizer;

pest()->group('database-free');

it('normalizes repeated identities, links and noise while preserving list order and null', function (): void {
    $id = fakeId('normalizer');
    $input = ['z' => [['id' => $id], ['id' => 42]], 'created_at' => '2026-01-01T12:00:00Z', 'actor_id' => $id, 'link' => '/messages/'.$id, 'signature' => 'abc', 'nullable' => null];
    $normalized = GoldenNormalizer::normalize($input);
    expect($normalized['actor_id'])->toBe('<id:1>')
        ->and($normalized['z'])->toBe([['id' => '<id:1>'], ['id' => '<id:2>']])
        ->and($normalized['link'])->toBe('/messages/<id:1>')
        ->and($normalized['created_at'])->toBe('<ts>')
        ->and($normalized['nullable'])->toBeNull()
        ->and($normalized['signature'])->toBe('<secret>')
        ->and(GoldenNormalizer::json($input))->toBe(GoldenNormalizer::json(array_reverse($input, true)));
});

it('sorts only explicitly documented unordered collections before assigning identities', function (): void {
    $input = ['members' => [['user_id' => fakeId('alice'), 'role' => 'owner'], ['user_id' => fakeId('bob'), 'role' => 'member']], 'messages' => [['body' => 'second'], ['body' => 'first']]];
    $reversed = $input;
    $reversed['members'] = array_reverse($input['members']);
    $rules = [['path' => 'members', 'key' => 'user_id']];
    expect(GoldenNormalizer::normalize($input, unorderedPaths: $rules))->toBe(GoldenNormalizer::normalize($reversed, unorderedPaths: $rules))
        ->and(GoldenNormalizer::normalize($input, unorderedPaths: $rules)['messages'])->toBe($input['messages']);
});
