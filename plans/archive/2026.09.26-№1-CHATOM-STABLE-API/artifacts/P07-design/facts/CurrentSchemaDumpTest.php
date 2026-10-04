<?php

declare(strict_types=1);

use Chatom\Panels\Panel;
use Chatom\Schema\PanelTablesBuilder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function p07Dump(array $tables): array
{
    $out = [];
    sort($tables);
    foreach ($tables as $t) {
        if ($t === 'migrations') {
            continue;
        }
        $cols = [];
        foreach (Schema::getColumns($t) as $c) {
            $cols[] = [$c['name'], $c['type'], $c['nullable'] ? 'null' : 'notnull', $c['default'] === null ? '-' : (string) $c['default'], $c['auto_increment'] ? 'ai' : ''];
        }
        $idx = [];
        foreach (Schema::getIndexes($t) as $i) {
            $idx[] = [$i['name'], implode(',', $i['columns']), $i['primary'] ? 'primary' : ($i['unique'] ? 'unique' : 'index')];
        }
        usort($idx, fn ($a, $b) => strcmp($a[0], $b[0]));
        $fks = [];
        foreach (Schema::getForeignKeys($t) as $f) {
            $fks[] = [$f['name'] ?? '', implode(',', $f['columns']), $f['foreign_table'].'('.implode(',', $f['foreign_columns']).')', $f['on_delete'] ?? ''];
        }
        $out[$t] = ['columns' => $cols, 'indexes' => $idx, 'foreign_keys' => $fks];
    }

    return $out;
}

it('dumps the current schema', function (): void {
    $root = realpath(__DIR__.'/../../');
    $order = [];
    Artisan::call('migrate', ['--force' => true]);
    foreach (DB::table('migrations')->orderBy('id')->get() as $m) {
        $order[] = $m->migration;
    }
    $default = p07Dump(Schema::getTableListing(schemaQualified: false));

    $before = Schema::getTableListing(schemaQualified: false);
    $crm = (new Panel)->id('crm')->tablePrefix('crm_chat')->idStrategy('bigint');
    (new PanelTablesBuilder)->createAll($crm);
    $after = Schema::getTableListing(schemaQualified: false);
    $prefixed = p07Dump(array_values(array_diff($after, $before)));

    file_put_contents($root.'/p07-schema.json', json_encode(['migrations' => $order, 'default' => $default, 'prefixed_bigint' => $prefixed], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    expect(true)->toBeTrue();
});
