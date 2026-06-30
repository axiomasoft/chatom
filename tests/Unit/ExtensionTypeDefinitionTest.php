<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Contracts\Extensions\ExtensionHandler;
use Chatom\Contracts\Extensions\ExtensionPayload;
use Chatom\Data\Extensions\LinkCardData;
use Chatom\Exceptions\Extensions\InvalidExtensionDefinitionException;
use Chatom\Support\ExtensionTypeDefinition;
use Illuminate\Database\Eloquent\Model;

/*
|--------------------------------------------------------------------------
| ExtensionTypeDefinition — guarded, config-cache-safe VO (A1)
|--------------------------------------------------------------------------
|
| Mirrors ChannelTypesTest's ChannelTypeDefinition coverage: constructor
| defaults, fromArray() hydration and with() immutability. Pins the guard()
| invariants new to this VO — the `vendor.kind` slug shape, the enum-ish
| storage/referencePolicy/nodeKind fields, the interactive ⇒ handler-required
| rule, and the class-string contract check (review finding #4: a declared
| handler/payload/model class must EXIST and implement its contract) — each
| surfacing InvalidExtensionDefinitionException at construction.
|
| Stateless, dependency-free — constructed directly, no DB. A Unit test. The two
| local stubs are real, contract-satisfying classes so the hydration/immutability
| cases pass the #4 guard (which now rejects a non-existent or wrong-typed class).
*/

/**
 * A real ExtensionHandler stub for the definition cases that need a valid handler
 * class-string (the #4 guard verifies is_a(ExtensionHandler::class)).
 */
final class FakePollHandler implements ExtensionHandler
{
    /**
     * @return array<string, mixed>
     */
    public function handle(string $actionId, mixed $value, Model $instance, Chatable $actor): array
    {
        return [];
    }
}

/**
 * A real Eloquent model stub for the cases that need a valid child-model class-string
 * (the #4 guard verifies is_a(Model::class)).
 */
final class FakePollExtension extends Model
{
    protected $guarded = [];
}

/**
 * A class that exists but implements NEITHER ExtensionPayload, ExtensionHandler nor
 * Model — the wrong-contract case the #4 guard must reject (is_a fails).
 */
final class NotAnExtensionContract
{
    public string $marker = 'wrong-type';
}

it('applies the documented constructor defaults', function (): void {
    $definition = new ExtensionTypeDefinition(slug: 'acme.widget');

    expect($definition->slug)->toBe('acme.widget')
        ->and($definition->version)->toBe(1)
        ->and($definition->payload)->toBeNull()
        ->and($definition->interactive)->toBeFalse()
        ->and($definition->storage)->toBe(ExtensionTypeDefinition::STORAGE_INLINE)
        ->and($definition->referencePolicy)->toBe(ExtensionTypeDefinition::POLICY_SNAPSHOT)
        ->and($definition->handler)->toBeNull()
        ->and($definition->nodeKind)->toBe(ExtensionTypeDefinition::NODE_BLOCK);
});

it('reports whether it carries a payload contract via hasPayload()', function (): void {
    expect((new ExtensionTypeDefinition(slug: 'acme.bare'))->hasPayload())->toBeFalse()
        ->and((new ExtensionTypeDefinition(slug: 'acme.rich', payload: LinkCardData::class))->hasPayload())->toBeTrue();
});

// ===========================================================================
// guard() — slug format must be `vendor.kind` lowercase-kebab dot-separated
// ===========================================================================

it('rejects a malformed slug', function (string $slug): void {
    new ExtensionTypeDefinition(slug: $slug);
})->with([
    'no dot' => ['acmewidget'],
    'uppercase' => ['Acme.Widget'],
    'underscore' => ['acme.my_widget'],
    'space' => ['acme.my widget'],
    'leading dot' => ['.widget'],
    'trailing dot' => ['acme.'],
    'double dot' => ['acme..widget'],
    'empty' => [''],
])->throws(InvalidExtensionDefinitionException::class);

it('accepts a well-formed lowercase-kebab vendor.kind slug', function (string $slug): void {
    expect((new ExtensionTypeDefinition(slug: $slug))->slug)->toBe($slug);
})->with([
    'simple' => ['chatom.image'],
    'kebab kind' => ['chatom.link-card'],
    'kebab vendor' => ['my-vendor.poll'],
    'numeric' => ['acme1.kind2'],
]);

// ===========================================================================
// guard() — enum-ish storage / referencePolicy / nodeKind fields
// ===========================================================================

it('rejects an out-of-set storage value', function (): void {
    new ExtensionTypeDefinition(slug: 'acme.widget', storage: 'database');
})->throws(InvalidExtensionDefinitionException::class);

it('rejects an out-of-set referencePolicy value', function (): void {
    new ExtensionTypeDefinition(slug: 'acme.widget', referencePolicy: 'live');
})->throws(InvalidExtensionDefinitionException::class);

it('rejects an out-of-set nodeKind value', function (): void {
    new ExtensionTypeDefinition(slug: 'acme.widget', nodeKind: 'floating');
})->throws(InvalidExtensionDefinitionException::class);

it('accepts every legal storage value', function (string $storage): void {
    // A child_table kind requires a child model (Slice 4); inline/attachment must not.
    $model = $storage === ExtensionTypeDefinition::STORAGE_CHILD_TABLE ? FakePollExtension::class : null;

    expect((new ExtensionTypeDefinition(slug: 'acme.widget', storage: $storage, model: $model))->storage)
        ->toBe($storage);
})->with([
    ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
    ExtensionTypeDefinition::STORAGE_INLINE,
    ExtensionTypeDefinition::STORAGE_ATTACHMENT,
]);

it('accepts every legal referencePolicy value', function (string $policy): void {
    expect((new ExtensionTypeDefinition(slug: 'acme.widget', referencePolicy: $policy))->referencePolicy)->toBe($policy);
})->with([
    ExtensionTypeDefinition::POLICY_SNAPSHOT,
    ExtensionTypeDefinition::POLICY_REFERENCE,
    ExtensionTypeDefinition::POLICY_BOTH,
]);

it('accepts every legal nodeKind value', function (string $kind): void {
    expect((new ExtensionTypeDefinition(slug: 'acme.widget', nodeKind: $kind))->nodeKind)->toBe($kind);
})->with([
    ExtensionTypeDefinition::NODE_BLOCK,
    ExtensionTypeDefinition::NODE_INLINE,
]);

// ===========================================================================
// guard() — interactive ⇒ handler required
// ===========================================================================

it('throws when an interactive definition omits its handler', function (): void {
    new ExtensionTypeDefinition(slug: 'acme.poll', interactive: true);
})->throws(
    InvalidExtensionDefinitionException::class,
    'An interactive extension [acme.poll] requires a handler class-string.',
);

it('allows an interactive definition that supplies a handler', function (): void {
    $definition = new ExtensionTypeDefinition(
        slug: 'acme.poll',
        interactive: true,
        handler: FakePollHandler::class,
    );

    expect($definition->interactive)->toBeTrue()
        ->and($definition->handler)->toBe(FakePollHandler::class);
});

it('allows a non-interactive definition with no handler', function (): void {
    expect((new ExtensionTypeDefinition(slug: 'acme.widget', interactive: false))->handler)->toBeNull();
});

// ===========================================================================
// guard() — child-model invariant tied to the storage tier (Slice 4)
// ===========================================================================

it('throws when a child_table definition omits its child model', function (): void {
    new ExtensionTypeDefinition(
        slug: 'acme.poll',
        storage: ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
    );
})->throws(
    InvalidExtensionDefinitionException::class,
    'A storage:child_table extension [acme.poll] requires a child model class-string.',
);

it('allows a child_table definition that supplies a child model', function (): void {
    $definition = new ExtensionTypeDefinition(
        slug: 'acme.poll',
        storage: ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
        model: FakePollExtension::class,
    );

    expect($definition->usesChildTable())->toBeTrue()
        ->and($definition->model)->toBe(FakePollExtension::class);
});

it('throws when a rowless definition declares a child model', function (string $storage): void {
    new ExtensionTypeDefinition(
        slug: 'acme.widget',
        storage: $storage,
        model: 'App\\Extensions\\WidgetExtension',
    );
})->with([
    'inline' => [ExtensionTypeDefinition::STORAGE_INLINE],
    'attachment' => [ExtensionTypeDefinition::STORAGE_ATTACHMENT],
])->throws(
    InvalidExtensionDefinitionException::class,
);

it('reports usesChildTable() false for an inline/attachment kind', function (string $storage): void {
    expect((new ExtensionTypeDefinition(slug: 'acme.widget', storage: $storage))->usesChildTable())->toBeFalse();
})->with([
    'inline' => [ExtensionTypeDefinition::STORAGE_INLINE],
    'attachment' => [ExtensionTypeDefinition::STORAGE_ATTACHMENT],
]);

// ===========================================================================
// fromArray() — config-cache-safe hydration round-trip
// ===========================================================================

it('hydrates every field from a snake_case config array', function (): void {
    $definition = ExtensionTypeDefinition::fromArray([
        'slug' => 'acme.poll',
        'version' => 4,
        'payload' => LinkCardData::class,
        'interactive' => true,
        'storage' => ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
        'reference_policy' => ExtensionTypeDefinition::POLICY_BOTH,
        'handler' => FakePollHandler::class,
        'node_kind' => ExtensionTypeDefinition::NODE_INLINE,
        'model' => FakePollExtension::class,
    ]);

    expect($definition->slug)->toBe('acme.poll')
        ->and($definition->version)->toBe(4)
        ->and($definition->payload)->toBe(LinkCardData::class)
        ->and($definition->interactive)->toBeTrue()
        ->and($definition->storage)->toBe(ExtensionTypeDefinition::STORAGE_CHILD_TABLE)
        ->and($definition->referencePolicy)->toBe(ExtensionTypeDefinition::POLICY_BOTH)
        ->and($definition->handler)->toBe(FakePollHandler::class)
        ->and($definition->nodeKind)->toBe(ExtensionTypeDefinition::NODE_INLINE)
        ->and($definition->model)->toBe(FakePollExtension::class);
});

it('falls back to constructor defaults for omitted config keys', function (): void {
    $definition = ExtensionTypeDefinition::fromArray(['slug' => 'acme.widget']);

    expect($definition->version)->toBe(1)
        ->and($definition->payload)->toBeNull()
        ->and($definition->interactive)->toBeFalse()
        ->and($definition->storage)->toBe(ExtensionTypeDefinition::STORAGE_INLINE)
        ->and($definition->referencePolicy)->toBe(ExtensionTypeDefinition::POLICY_SNAPSHOT)
        ->and($definition->handler)->toBeNull()
        ->and($definition->nodeKind)->toBe(ExtensionTypeDefinition::NODE_BLOCK);
});

it('rejects a config array without a non-empty string slug', function (mixed $slug): void {
    ExtensionTypeDefinition::fromArray($slug === '__absent__' ? [] : ['slug' => $slug]);
})->with([
    'absent' => ['__absent__'],
    'empty string' => [''],
    'integer' => [42],
    'null' => [null],
])->throws(InvalidExtensionDefinitionException::class);

it('collapses an empty payload/handler config value to null', function (): void {
    $definition = ExtensionTypeDefinition::fromArray([
        'slug' => 'acme.widget',
        'payload' => '',
        'handler' => '',
    ]);

    expect($definition->payload)->toBeNull()
        ->and($definition->handler)->toBeNull();
});

// ===========================================================================
// with() — immutable copy with overridden fields
// ===========================================================================

it('returns an immutable copy with overridden fields', function (): void {
    $original = new ExtensionTypeDefinition(slug: 'acme.widget');

    $copy = $original->with(
        version: 5,
        payload: LinkCardData::class,
        storage: ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
        nodeKind: ExtensionTypeDefinition::NODE_INLINE,
        model: FakePollExtension::class,
    );

    expect($copy->version)->toBe(5)
        ->and($copy->payload)->toBe(LinkCardData::class)
        ->and($copy->storage)->toBe(ExtensionTypeDefinition::STORAGE_CHILD_TABLE)
        ->and($copy->model)->toBe(FakePollExtension::class)
        ->and($copy->nodeKind)->toBe(ExtensionTypeDefinition::NODE_INLINE)
        // untouched fields carry over from the original
        ->and($copy->slug)->toBe('acme.widget')
        ->and($copy->interactive)->toBeFalse()
        ->and($copy->referencePolicy)->toBe(ExtensionTypeDefinition::POLICY_SNAPSHOT)
        ->and($copy->handler)->toBeNull();
});

it('does not mutate the source definition on with()', function (): void {
    $original = new ExtensionTypeDefinition(slug: 'acme.widget', version: 1);

    $original->with(
        version: 99,
        storage: ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
        model: FakePollExtension::class,
    );

    expect($original->version)->toBe(1)
        ->and($original->storage)->toBe(ExtensionTypeDefinition::STORAGE_INLINE)
        ->and($original->model)->toBeNull();
});

it('re-guards on with() so an override into an illegal value still throws', function (): void {
    (new ExtensionTypeDefinition(slug: 'acme.widget'))->with(storage: 'database');
})->throws(InvalidExtensionDefinitionException::class);

// ===========================================================================
// guard() — class-string CONTRACT check (review finding #4, Slice 6a): a declared
// payload/handler/model must EXIST and is-a its contract, or the definition is a
// boot-time misconfiguration (fail fast at construction, not deep in the path).
// ===========================================================================

it('rejects a payload class-string that does not exist', function (): void {
    new ExtensionTypeDefinition(slug: 'acme.poll', payload: 'App\\Extensions\\GhostPayload');
})->throws(
    InvalidExtensionDefinitionException::class,
    'The payload class [App\\Extensions\\GhostPayload] declared by extension [acme.poll] does not exist.',
);

it('rejects a handler class-string that does not exist', function (): void {
    new ExtensionTypeDefinition(slug: 'acme.poll', interactive: true, handler: 'App\\Extensions\\GhostHandler');
})->throws(
    InvalidExtensionDefinitionException::class,
    'The handler class [App\\Extensions\\GhostHandler] declared by extension [acme.poll] does not exist.',
);

it('rejects a model class-string that does not exist', function (): void {
    new ExtensionTypeDefinition(
        slug: 'acme.poll',
        storage: ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
        model: 'App\\Extensions\\GhostExtension',
    );
})->throws(
    InvalidExtensionDefinitionException::class,
    'The model class [App\\Extensions\\GhostExtension] declared by extension [acme.poll] does not exist.',
);

it('rejects a payload class that exists but is not an ExtensionPayload', function (): void {
    new ExtensionTypeDefinition(slug: 'acme.poll', payload: NotAnExtensionContract::class);
})->throws(
    InvalidExtensionDefinitionException::class,
    'must implement '.ExtensionPayload::class,
);

it('rejects a handler class that exists but is not an ExtensionHandler', function (): void {
    new ExtensionTypeDefinition(slug: 'acme.poll', interactive: true, handler: NotAnExtensionContract::class);
})->throws(
    InvalidExtensionDefinitionException::class,
    'must implement '.ExtensionHandler::class,
);

it('rejects a model class that exists but is not an Eloquent Model', function (): void {
    new ExtensionTypeDefinition(
        slug: 'acme.poll',
        storage: ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
        model: NotAnExtensionContract::class,
    );
})->throws(
    InvalidExtensionDefinitionException::class,
    'must implement '.Model::class,
);

it('rejects a wrong-contract class hydrated through fromArray (the registration path)', function (): void {
    ExtensionTypeDefinition::fromArray([
        'slug' => 'acme.poll',
        'interactive' => true,
        'handler' => NotAnExtensionContract::class,
    ]);
})->throws(
    InvalidExtensionDefinitionException::class,
    'must implement '.ExtensionHandler::class,
);

it('accepts contract-satisfying class-strings for payload, handler and model', function (): void {
    $definition = new ExtensionTypeDefinition(
        slug: 'acme.poll',
        payload: LinkCardData::class,
        interactive: true,
        storage: ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
        handler: FakePollHandler::class,
        model: FakePollExtension::class,
    );

    expect($definition->payload)->toBe(LinkCardData::class)
        ->and($definition->handler)->toBe(FakePollHandler::class)
        ->and($definition->model)->toBe(FakePollExtension::class);
});
