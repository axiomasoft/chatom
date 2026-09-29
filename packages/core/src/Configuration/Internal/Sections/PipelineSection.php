<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Settings\PipelineSettings;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Internal\Pipeline\ApplyContentFilters;
use Chatom\Messages\Internal\Pipeline\AuthorizeSender;
use Chatom\Messages\Internal\Pipeline\BroadcastMessage;
use Chatom\Messages\Internal\Pipeline\EnforceRateLimit;
use Chatom\Messages\Internal\Pipeline\NormalizeContent;
use Chatom\Messages\Internal\Pipeline\NotifyOfflineMembers;
use Chatom\Messages\Internal\Pipeline\ParseMentions;
use Chatom\Messages\Internal\Pipeline\PersistExtensionNodeState;
use Chatom\Messages\Internal\Pipeline\PersistMentions;
use Chatom\Messages\Internal\Pipeline\PersistMessage;
use Chatom\Messages\Internal\Pipeline\RecordOutboxEvent;
use Chatom\Messages\Internal\Pipeline\SendMessagePipeline;
use Chatom\Messages\Internal\Pipeline\ValidateContent;

final class PipelineSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.pipeline';
    }

    public function settingsClass(): string
    {
        return PipelineSettings::class;
    }

    public function compile(ConfigReader $config): PipelineSettings
    {
        $pipes = $config->classList('send_message', [ValidateContent::class, NormalizeContent::class, ParseMentions::class, AuthorizeSender::class, ApplyContentFilters::class, EnforceRateLimit::class, PersistMessage::class, PersistMentions::class, PersistExtensionNodeState::class, BroadcastMessage::class, RecordOutboxEvent::class, NotifyOfflineMembers::class], MessagePipe::class);

        try {
            SendMessagePipeline::assertMandatoryStages($pipes);
        } catch (InvalidConfigurationException $e) {
            $config->fail('send_message', $e->getMessage());
        }

        return new PipelineSettings($pipes);
    }
}
