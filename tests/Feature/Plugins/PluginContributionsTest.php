<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Plugin\AttachmentMessageContribution;
use Chatom\Attachments\Internal\Services\AttachmentsSignedUrlCheck;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Plugins\Internal\PluginContributions;

pest()->group('database-free');

it('serves the companion contributions to core consumers from the graph', function (): void {
    $contributions = app(PluginContributions::class);

    expect(array_map(static fn (object $contributor): string => $contributor::class, $contributions->messageContributors()))
        ->toBe([AttachmentMessageContribution::class])
        ->and($contributions->telemetryLabels('failure_class'))->not->toBeEmpty()
        ->and(array_map(static fn (object $check): string => $check::class, $contributions->healthChecks()))->toContain(AttachmentsSignedUrlCheck::class)
        ->and(app(RuntimeDefinitions::class)->plugins->capabilityIds())->toContain('attachments');
});
