<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule;
use Illuminate\Container\Container;

pest()->group('database-free');

it('resolves the actor and space once per viewer decision', function (): void {
    $previous = Container::getInstance();
    $container = new Container;
    $actor = $this->createStub(Actor::class);
    $channel = $this->createMock(Channel::class);
    $channel->method('getKey')->willReturn('channel');
    $channel->expects($this->once())->method('chatomSpaceId')->willReturn('default');
    $directory = $this->createMock(ActorDirectory::class);
    $directory->expects($this->once())->method('refOf')->with($actor)->willReturn(ActorRef::of('user', 'reader'));
    $authorizer = $this->createStub(Authorizer::class);
    $authorizer->method('can')->willReturn(true);
    $container->instance(ActorDirectory::class, $directory);
    $container->instance(Authorizer::class, $authorizer);
    Container::setInstance($container);

    try {
        expect(ReadVisibilityRule::forViewer($actor, $channel)->includesWithheld)->toBeTrue();
    } finally {
        Container::setInstance($previous);
    }
});
