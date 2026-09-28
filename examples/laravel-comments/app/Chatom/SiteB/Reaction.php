<?php

declare(strict_types=1);

namespace App\Chatom\SiteB;

use Chatom\Reactions\Models\Reaction as BaseReaction;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

final class Reaction extends BaseReaction
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_b';

    protected string $chatomEntity = 'reactions';
}
