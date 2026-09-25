<?php

declare(strict_types=1);

namespace App\Chatom\SiteA;

use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Reactions\Reaction as BaseReaction;

final class Reaction extends BaseReaction
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_a';

    protected string $chatomEntity = 'reactions';
}
