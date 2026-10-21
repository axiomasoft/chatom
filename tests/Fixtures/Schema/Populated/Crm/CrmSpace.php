<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Populated\Crm;

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;
use Chatom\Tests\Fixtures\Schema\Populated\PopulatedBaseline;

/**
 * The crm space of the populated installation as the host declares it at runtime: the same id strategy, prefix and
 * table map the fixture schema installs, and a model of its own for every entity it stores.
 */
final class CrmSpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id(PopulatedBaseline::CRM)->idStrategy('bigint')->tablePrefix('crm_chat')
            ->connection(PopulatedBaseline::CONNECTION)->tables(PopulatedBaseline::CRM_TABLES)->channelType('messaging')
            ->models([
                'channel' => CrmChannel::class, 'member' => CrmMember::class, 'message' => CrmMessage::class,
                'reaction' => CrmReaction::class, 'pin' => CrmPin::class, 'mention' => CrmMention::class,
                // The entity key exists only while the attachments package runs: a host that leaves it unregistered or disabled drops it.
                ...(in_array(AttachmentsPlugin::class, Plugins::registered(app()), true) && ! in_array('chatom.attachments', (array) config('chatom.plugins.disabled', []), true) ? ['attachment' => CrmAttachment::class] : []),
            ]);
    }
}
