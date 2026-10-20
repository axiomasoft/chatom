<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Tests\Fixtures;

use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

final class ProfileLedgerSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('ledger')->tablePrefix('profile_ledger');
    }
}
