<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3).'/scripts/generate-api-reference.php';

test('generated PHP and TS export pages equal the approved public inventory', function (): void {
    $root = dirname(__DIR__, 3);
    $result = chatomApiRefCheck($root);

    expect($result['errors'])->toBe([]);
    expect($result['ok'])->toBeTrue();

    $payload = chatomApiRefRender($root)['payload'];
    $inputs = chatomApiRefLoadJson($root.'/tests/Consumers/Docs/api-reference-inputs.json');

    expect($payload['php']['contracts'])->toEqualCanonicalizing($inputs['php']['contracts']);
    expect($payload['php']['exceptions'])->toEqualCanonicalizing($inputs['php']['exceptions']);
    expect($payload['php']['facade_methods'])->toEqualCanonicalizing($inputs['php']['facade_methods']);
    expect($payload['php']['commands'])->toEqualCanonicalizing($inputs['php']['commands']);
    expect($payload['ts_exports'])->toEqualCanonicalizing($inputs['ts_exports']);
    expect(array_column($payload['packages'], 'name'))->not->toContain('axiomasoft/chatom-core');
});

test('public-export generator is byte-identical across two runs', function (): void {
    $root = dirname(__DIR__, 3);
    $first = chatomApiRefRender($root);
    $second = chatomApiRefRender($root);

    expect($first['json'])->toBe($second['json']);
    expect($first['php_md'])->toBe($second['php_md']);
    expect($first['ts_md'])->toBe($second['ts_md']);
});
