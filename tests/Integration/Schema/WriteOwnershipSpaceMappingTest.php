<?php

declare(strict_types=1);

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Arch\Support\WriteOwnership;
use Chatom\Tests\Support\Schema\SchemaDdl;

pest()->group('shared-baseline');

/**
 * Write ownership follows the compiled component of a logical table, not a physical prefix: this resolves every
 * physical table of a default, a custom-prefix and an alternate-connection space through the real compiled mapping
 * and compares it with the owner the write gate attributes. The static scanner executes no SQL here either.
 *
 * @return array<string, array<string, string>> space => logical => physical
 */
function writeOwnershipCompiledMappings(): array
{
    config()->set('database.connections.ownership_second', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
    $compiled = SchemaDdl::compile([
        new SchemaSpace('default', true, 'testing', '', IdStrategy::Uuid7, 'chatom'),
        new SchemaSpace('crm', false, 'testing', '', IdStrategy::Bigint, 'crm_chat'),
        new SchemaSpace('second', false, 'ownership_second', '', IdStrategy::Ulid, 'crm_chat'),
    ]);
    $logical = array_keys(json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Schema/logical-ownership.json'), true, flags: JSON_THROW_ON_ERROR)['tables']);
    $mappings = [];

    foreach (['default', 'crm', 'second'] as $id) {
        $space = $compiled->space($id);
        expect($space)->not->toBeNull();

        foreach ($logical as $table) {
            $mappings[$id][$table] = $space->table($table);
        }
    }

    return $mappings;
}

it('attributes every physical table of every compiled space to the owner of its logical component', function (): void {
    $catalogue = OwnersCatalogue::repository();
    $expected = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Schema/logical-ownership.json'), true, flags: JSON_THROW_ON_ERROR)['tables'];
    $components = [];

    foreach ($catalogue->owners() as $owner) {
        foreach ($catalogue->category($owner, 'schema-components') as $component) {
            $components[$component] = $owner;
        }
    }

    foreach (writeOwnershipCompiledMappings() as $space => $mapping) {
        expect($mapping)->not->toBeEmpty();

        foreach ($mapping as $logical => $physical) {
            expect(WriteOwnership::ownerOfMapped($catalogue, $mapping, $physical))->toBe($components[$expected[$logical]], "{$space}: {$physical}");
        }
        // A physical name outside the mapping has no owner here: a wrong mapping never borrows another component's.
        expect(WriteOwnership::ownerOfMapped($catalogue, $mapping, 'unmapped_chat_messages'))->toBeNull();
    }
});

it('keeps the owner under a custom prefix and an alternate connection, and rejects a foreign write there', function (): void {
    $catalogue = OwnersCatalogue::repository();
    $mappings = writeOwnershipCompiledMappings();

    expect($mappings['crm']['messages'])->toBe('crm_chat_messages')
        ->and($mappings['second']['messages'])->toBe('crm_chat_messages')
        ->and(WriteOwnership::ownerOfMapped($catalogue, $mappings['crm'], 'crm_chat_messages'))->toBe('core')
        ->and(WriteOwnership::ownerOfMapped($catalogue, $mappings['second'], $mappings['second']['topics']))->toBe('forum');

    // The same custom-prefix name written from a feature is attributed to core by the scanner.
    $source = <<<'PHP'
<?php

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Support\Facades\DB;

final class CustomPrefixProbe
{
    public function run(): void
    {
        DB::connection('ownership_second')->table('crm_chat_messages')->where('id', 1)->update(['body' => 'x']);
    }
}
PHP;
    $path = substr($catalogue->directories('src')['forum'], strlen($catalogue->root) + 1).'/Internal/Persistence/CustomPrefixProbe.php';
    $report = WriteOwnership::report($catalogue, [$path => $source]);
    $mine = array_values(array_filter($report['violations'], static fn (string $violation): bool => str_contains($violation, 'CustomPrefixProbe')));

    expect($mine)->toHaveCount(1)
        ->and($mine[0])->toContain('query-update writes physical:crm_chat_messages owned by core, not by forum')
        ->and($mine[0])->toMatch('~CustomPrefixProbe\.php:\d+~');
});
