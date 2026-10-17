<?php

declare(strict_types=1);

test('the TypeScript and forum examples import packed package names', function (): void {
    $root = dirname(__DIR__, 3);
    $scenario = $root.'/examples/typescript-chat/scenarios.mjs';
    $chatReadme = $root.'/examples/typescript-chat/README.md';
    $forumReadme = $root.'/examples/forum/README.md';

    expect($scenario)->toBeFile();
    expect($chatReadme)->toBeFile();
    expect($forumReadme)->toBeFile();

    $code = (string) file_get_contents($scenario);

    expect($code)->toContain('import("@axiomasoft/chatom")')
        ->and($code)->toContain('import("@axiomasoft/chatom/forum")')
        ->and($code)->not->toContain('require("@axiomasoft/chatom")')
        ->and($code)->not->toContain('require("@axiomasoft/chatom/forum")')
        ->and($code)->not->toContain('packages/core/js/core/src')
        ->and($code)->not->toContain('file:../packages');

    $chat = (string) file_get_contents($chatReadme);
    $forum = (string) file_get_contents($forumReadme);

    expect($chat)->toContain('pnpm --filter')
        ->and($chat)->toContain('@axiomasoft/chatom')
        ->and($forum)->toContain('pnpm --filter')
        ->and($forum)->toContain('@axiomasoft/chatom/forum');
});
