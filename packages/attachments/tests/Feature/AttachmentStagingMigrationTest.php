<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Schema\AttachmentStagingSchema;
use Chatom\Spaces\Space;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('upgrades a populated legacy attachment table without changing existing rows', function (): void {
    $table = 'chatom_attachment_upgrade_probe';
    $schema = Schema::connection('testing');
    $schema->dropIfExists($table);

    try {
        $schema->create($table, function (Blueprint $blueprint): void {
            $blueprint->string('id')->primary();
            $blueprint->string('url');
            $blueprint->string('state')->default('finalized');
        });
        DB::connection('testing')->table($table)->insert([
            'id' => 'legacy-1',
            'url' => 'https://legacy.test/file',
            'state' => 'finalized',
        ]);

        $space = (new Space)->id('upgrade')->connection('testing')->tables(['attachments' => $table]);
        $upgrade = new AttachmentStagingSchema;
        $upgrade->apply($space);
        $upgrade->apply($space);

        expect($schema->hasColumn($table, 'channel_id'))->toBeTrue()
            ->and($schema->hasColumn($table, 'storage_driver'))->toBeTrue()
            ->and(DB::connection('testing')->table($table)->where('id', 'legacy-1')->first()->url)
            ->toBe('https://legacy.test/file');
    } finally {
        $schema->dropIfExists($table);
    }
});
