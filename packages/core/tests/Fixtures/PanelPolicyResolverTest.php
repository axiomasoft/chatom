<?php

declare(strict_types=1);

use Chatom\Authorization\Internal\Policies\MessagePolicy;
use Chatom\Authorization\Policies\ChannelPolicy;

final readonly class FixtureChannelPolicy extends ChannelPolicy {}

final readonly class FixtureMessagePolicy extends MessagePolicy {}

final readonly class ForeignChannelPolicy {}

final readonly class ForeignMessagePolicy {}
