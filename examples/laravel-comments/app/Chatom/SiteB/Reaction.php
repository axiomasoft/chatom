<?php

declare(strict_types=1);

namespace App\Chatom\SiteB;

use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Reactions\Reaction as BaseReaction;

final class Reaction extends BaseReaction
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_b';

    protected string $chatomEntity = 'reactions';
}
