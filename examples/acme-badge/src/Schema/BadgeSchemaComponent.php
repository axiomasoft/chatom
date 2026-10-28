<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Schema;

use Acme\ChatomBadge\Schema\Steps\V1_CreateBadgeAwards;
use Acme\ChatomBadge\Schema\Steps\V2_CreateBadgeProjection;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;

final class BadgeSchemaComponent implements SchemaComponent
{
    public function id(): string
    {
        return 'acme_badge';
    }

    public function tables(): array
    {
        return ['badge_awards', 'badge_award_projection'];
    }

    public function steps(): array
    {
        return [
            '2026_10_02_000001_create_badge_awards' => V1_CreateBadgeAwards::class,
            '2026_10_29_000002_create_badge_projection' => V2_CreateBadgeProjection::class,
        ];
    }

    public function dependsOn(): array
    {
        return ['core'];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return true;
    }
}
