<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/scripts/architecture-conformance.php';

test('documentation boundary accepts classified API SPI and package owned examples', function (): void {
    $types = ['Chatom\\Operations\\Contracts\\Operations' => true, 'Chatom\\Outbox\\DeliveryWriter' => true];
    $document = <<<'MD'
```php
use Chatom\Operations\Contracts\Operations;
final class AwardController { public function __construct(private Operations $operations) {} }
$writer = resolve(\Chatom\Outbox\DeliveryWriter::class);
```
[writer](../../packages/core/src/Outbox/DeliveryWriter.php)
`Acme\ChatomBadge\Operations\AwardBadgeCommand`
MD;
    expect(conformanceDocumentationBoundary($document, 'docs/advanced/example.md', $types))->toBe([]);
});

test('documentation boundary accepts multiline classified API SPI grouped imports', function (): void {
    $types = ['Chatom\\Operations\\Contracts\\Operations' => true, 'Chatom\\Operations\\Contracts\\ReceiptPolicy' => true];
    $document = <<<'MD'
```php
use Chatom\Operations\Contracts\{
    Operations,
    ReceiptPolicy as BadgeReceipts,
};
```
MD;
    expect(conformanceDocumentationBoundary($document, 'docs/advanced/example.md', $types))->toBe([]);
});

test('documentation boundary rejects multiline core and sibling Internal grouped imports at their source line', function (string $namespace, string $member): void {
    $document = "Introduction\n```php\nuse {$namespace}\\{\n    {$member} as Hidden,\n};\n```";

    expect(conformanceDocumentationBoundary($document, 'packages/poll/docs/guide.md', []))
        ->toBe(['DOC_INTERNAL_TYPE packages/poll/docs/guide.md:4 '.$namespace.'\\'.$member]);
})->with([
    'core Internal' => ['Chatom\\Messages', 'Internal\\Reads\\SqlMessageListing'],
    'sibling Internal' => ['Chatom\\Forum', 'Internal\\Services\\ForumReads'],
]);

test('documentation boundary rejects core and sibling Internal FQCN imports and source links', function (string $snippet, string $diagnostic): void {
    $findings = conformanceDocumentationBoundary($snippet, 'packages/poll/docs/guide.md', []);
    expect(implode("\n", $findings))->toContain($diagnostic, 'packages/poll/docs/guide.md:');
})->with([
    ['```php'."\n".'use Chatom\\Messages\\Internal\\Reads\\SqlMessageListing;'."\n".'```', 'DOC_INTERNAL_TYPE'],
    ['`\\Chatom\\Forum\\Internal\\Services\\ForumReads::class`', 'DOC_INTERNAL_TYPE'],
    ['```php'."\n".'use Chatom\\Messages\\{Internal\\Service as Hidden, Data\\MessageId};'."\n".'```', 'DOC_INTERNAL_TYPE'],
    ['[helper](../../core/src/Messages/Internal/Reads/SqlMessageListing.php#L10)', 'DOC_INTERNAL_LINK'],
    ['[sibling](../../forum/src/Internal/Services/ForumReads.php)', 'DOC_INTERNAL_LINK'],
    ['```php'."\n".'class Example extends \\Chatom\\Messages\\Internal\\Service {}', 'DOC_INTERNAL_TYPE'],
]);

test('documentation boundary rejects an unpublished class instead of blessing a plausible name', function (): void {
    expect(implode("\n", conformanceDocumentationBoundary('`Chatom\\Events\\ImaginaryWriter::class`', 'guide.md', [])))
        ->toContain('DOC_UNCLASSIFIED_TYPE', 'Chatom\\Events\\ImaginaryWriter');
});

test('documentation boundary is bounded to code references and source links', function (): void {
    expect(conformanceDocumentationBoundary('Ordinary prose can discuss Chatom\\Messages\\Internal\\Service without being a code example.', 'guide.md', []))->toBe([]);
    expect(conformanceDocumentationBoundary('`App\\Chatom\\Models\\HostMessage`', 'guide.md', []))->toBe([]);
});

test('package docs and author guides use classified extension boundaries', function (): void {
    expect(conformanceDocumentationFindings(dirname(__DIR__, 2)))->toBe([]);
});
