<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Attributes\Api;
use Chatom\Messages\Internal\Reads\ReadInputs;

#[Api(since: '1.0')]
final readonly class ChannelReference
{
    public function __construct(public string $tableAlias, public string $column = 'channel_id')
    {
        ReadInputs::identifier($tableAlias);
        ReadInputs::identifier($column);
    }
}
