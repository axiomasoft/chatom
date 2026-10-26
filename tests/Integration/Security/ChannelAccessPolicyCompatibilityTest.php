<?php

declare(strict_types=1);

use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Chatom\Tests\Fixtures\Composition\PublicListingPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('preserves active-seat view access for muted and archived channels while grants stay denied', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel)->update(['muted_until' => now()->addDay()]);
    $channel->update(['archived_at' => now()]);
    $access = app(ChannelAccess::class);
    $id = ChannelId::from($channel->getKey());
    $space = SpaceId::from('default');
    expect($access->view($space, $id, PortRows::viewer()))->toBeTrue()
        ->and($access->decide($space, $id, PortRows::viewer(), ChannelAction::SendMessage)->allowed)->toBeFalse()
        ->and($access->view($space, $id, PortRows::viewer('outsider')))->toBeFalse();
    $channel->delete();
    expect($access->view($space, $id, PortRows::viewer()))->toBeFalse();
});

it('uses the configured host view override without requiring a seat', function (): void {
    app()->bind(ChannelPolicy::class, PublicListingPolicy::class);
    $public = PortRows::channel('public');
    $private = PortRows::channel();
    PortRows::seat($private);
    $access = app(ChannelAccess::class);
    $space = SpaceId::from('default');
    expect($access->view($space, ChannelId::from($public->getKey()), PortRows::viewer()))->toBeTrue()
        ->and($access->view($space, ChannelId::from($private->getKey()), PortRows::viewer()))->toBeFalse();
});
