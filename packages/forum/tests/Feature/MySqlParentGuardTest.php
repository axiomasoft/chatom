<?php

declare(strict_types=1);

use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

it('rejects a cycle after a parent changed outside the readers old MySQL snapshot', function (): void {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('MySQL REPEATABLE READ needs two committed sessions.');
    }

    foreach ([ForumCategory::class, ForumTag::class] as $class) {
        $first = $class::query()->create(['slug' => 'cycle-first', 'title' => 'First']);
        $second = $class::query()->create(['slug' => 'cycle-second', 'title' => 'Second']);
        $connection = $first->getConnection();
        config(['database.connections.taxonomy_competitor' => config('database.connections.'.$connection->getName())]);
        $connection->beginTransaction();

        try {
            // Establish the consistent read before the other editor commits.
            $second = $second->fresh();
            $class::query()->whereKey($first->getKey())->value('parent_id');
            DB::connection('taxonomy_competitor')->table($first->getTable())->where('id', $first->getKey())->update(['parent_id' => $second->getKey()]);
            $second->parent_id = $first->getKey();
            expect(fn () => $second->save())->toThrow(ValidationException::class);
        } finally {
            $connection->rollBack();
            DB::purge('taxonomy_competitor');
        }
    }
});
