<?php

declare(strict_types=1);

namespace Chatom\Forum\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Chatom\Forum\Data\ForumSearchHitView;
use Chatom\Forum\Data\ForumSearchQuery;
use Chatom\Support\Data\Page;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ForumSearch
{
    /** @return Page<ForumSearchHitView> */
    public function search(ForumSearchQuery $query): Page;
}
