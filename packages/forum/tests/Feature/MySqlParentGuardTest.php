<?php

declare(strict_types=1);

use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

uses(DatabaseMigrations::class);

it('rejects raw self-parent inserts and updates while preserving parent deletion', function (): void {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('MySQL BEFORE trigger contract; other drivers retain their existing constraints.');
    }

    foreach ([(new ForumCategory)->getTable(), (new ForumTag)->getTable()] as $table) {
        assertSelfParentRejected($table);
    }
});

function assertSelfParentRejected(string $table): void
{
    $parent = fakeId('guard-parent');
    $child = fakeId('guard-child');
    $self = fakeId('guard-self');
    expect(fn () => DB::table($table)->insert(['id' => $self, 'parent_id' => $self, 'slug' => 'self', 'title' => 'Self']))->toThrow(QueryException::class, 'parent_check');
    DB::table($table)->insert(['id' => $parent, 'slug' => 'parent', 'title' => 'Parent']);
    DB::table($table)->insert(['id' => $child, 'parent_id' => $parent, 'slug' => 'child', 'title' => 'Child']);
    expect(fn () => DB::table($table)->where('id', $child)->update(['parent_id' => $child]))->toThrow(QueryException::class, 'parent_check');
    expect(DB::table($table)->where('id', $child)->value('parent_id'))->toBe($parent);
    DB::table($table)->where('id', $parent)->delete();
    expect(DB::table($table)->where('id', $child)->value('parent_id'))->toBeNull();
}
