<?php

declare(strict_types=1);

use Chatom\Attachments\Legacy\Internal\AttachmentMessageContribution;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Plugins\Internal\PluginContributions;

it('serves the companion contributions to core consumers from the graph', function (): void {
    $contributions = app(PluginContributions::class);

    expect(array_map(static fn (object $contributor): string => $contributor::class, $contributions->messageContributors()))
        ->toBe([AttachmentMessageContribution::class])
        ->and($contributions->telemetryLabels('failure_class'))->not->toBeEmpty()
        ->and($contributions->healthChecks())->toHaveCount(5)
        ->and(app(RuntimeDefinitions::class)->plugins->capabilityIds())->toContain('attachments');
});
