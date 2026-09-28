<?php

declare(strict_types=1);

use Chatom\Policies\Channels\ChannelPolicy;
use Chatom\Policies\Messages\MessagePolicy;

final readonly class FixtureChannelPolicy extends ChannelPolicy {}

final readonly class FixtureMessagePolicy extends MessagePolicy {}

final readonly class ForeignChannelPolicy {}

final readonly class ForeignMessagePolicy {}
