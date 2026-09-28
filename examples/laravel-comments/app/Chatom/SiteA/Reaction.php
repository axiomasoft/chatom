<?php

declare(strict_types=1);

namespace App\Chatom\SiteA;

use Chatom\Reactions\Models\Reaction as BaseReaction;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class Reaction extends BaseReaction
{
    use HasChatomSpace;

    protected string $chatomSpace = 'site_a';

    protected string $chatomEntity = 'reactions';
}
