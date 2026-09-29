<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Pipeline\ValidateAttachments;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\LegacyRegistration;

it('places attachment stages around their mandatory core anchors', function (): void {
    $graph = app(RuntimeDefinitions::class)->pipelines->get('message.send')->describe();
    $ids = array_map(static fn (string $line): string => preg_split('/\s+/', trim($line))[2], $graph);
    expect(array_search('core.parse-mentions', $ids, true))->toBeLessThan(array_search('attachments.validate', $ids, true))
        ->and(array_search('attachments.validate', $ids, true))->toBeLessThan(array_search('core.content-filters', $ids, true))
        ->and(array_search('core.persist-mentions', $ids, true))->toBeLessThan(array_search('attachments.persist', $ids, true))
        ->and(array_search('attachments.persist', $ids, true))->toBeLessThan(array_search('core.attach-nodes', $ids, true));
});

it('rejects a missing core anchor when compiling a contribution', function (): void {
    LegacyRegistration::stage(app(), StageDefinition::make('test.invalid')->for('message.send')->in(Phase::Validate)
        ->after('core.missing')->handledBy(ValidateAttachments::class));
    ChatomConfig::override([]);
    expect(fn () => app(RuntimeDefinitions::class))->toThrow(InvalidPipelineException::class);
});
