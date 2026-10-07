<?php

declare(strict_types=1);

use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Illuminate\Database\Eloquent\Builder;

/** @extends Builder<ForumTopic> */
final class AnalysisBuilder extends Builder
{
    public static function nativeStatic(): void {}
}

function invalidCalls(AnalysisBuilder $builder): void
{
    $builder->nativeStatic();
    ForumTopic::query()->withSlug(123);
    ForumTopic::query()->nonexistentMethod();
}

function wrongModelReturn(): ForumTag
{
    return ForumTopic::query()->withSlug('topic')->orderBy('channel_id')->firstOrFail();
}
