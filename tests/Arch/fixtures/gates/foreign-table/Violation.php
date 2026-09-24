<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Gates\ForeignTable;

use Illuminate\Support\Facades\Schema;

final class Violation
{
    public function mutate(): void
    {
        Schema::table('chatom_forum_topics', function (): void {});
    }
}
