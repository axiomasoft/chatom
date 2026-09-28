<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\GlossaryScanner;

function glossaryGateData(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/glossary-forbidden.json'), true, 512, JSON_THROW_ON_ERROR);
}

test('retired glossary names do not appear in code, contracts, clients or docs', function (): void {
    expect(GlossaryScanner::scan(getenv('CHATOM_GLOSSARY_ROOT') ?: dirname(__DIR__, 2), glossaryGateData()))->toBe([]);
});

test('glossary mutation: retired names in a fixture are reported', function (): void {
    expect(GlossaryScanner::scan(__DIR__.'/fixtures/glossary', glossaryGateData()))
        ->toBe([
            'Violation.php:7 A01 Chat'.'able (use Actor)',
            'Violation.php:9 G07 Pan'.'elRegistry (use SpaceRegistry)',
            'Violation.php:9 S02 Pan'.'el (use Space)',
        ]);

    $data = glossaryGateData();
    $entry = $data['preserve'][0];
    $root = sys_get_temp_dir().'/chatom-glossary-'.bin2hex(random_bytes(8));
    $file = $root.'/'.$entry['path'];
    mkdir(dirname($file), 0700, true);

    try {
        file_put_contents($file, $entry['contains']);
        expect(GlossaryScanner::scan($root, $data))->toBe([]);
        file_put_contents($file, $entry['contains'].' '.$entry['term']);
        $hits = GlossaryScanner::scan($root, $data);
        expect($hits)->toHaveCount(1)
            ->and($hits[0])->toContain(' '.$entry['rule'].' '.$entry['term'].' ');
        file_put_contents($file, $entry['contains'].' Pan'.'elRegistry');
        expect(GlossaryScanner::scan($root, $data))->toHaveCount(2);
        file_put_contents($file, "\0".'Pan'.'elRegistry');
        expect(GlossaryScanner::scan($root, $data))->toBe([]);
        file_put_contents($file, 'Pan'.'elRegistry');
        $excluded = $root.'/vendor';
        rename(dirname($file), $excluded);
        expect(GlossaryScanner::scan($root, $data))->toBe([]);
        rename($excluded, dirname($file));
    } finally {
        unlink($file);
        rmdir(dirname($file));
        rmdir(dirname($file, 2));
        rmdir($root);
    }
});
