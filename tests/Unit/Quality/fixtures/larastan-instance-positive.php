<?php

declare(strict_types=1);

use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** @property string|null $name */
final class AnalysisModel extends Model
{
    use SoftDeletes;

    /**
     * @param  Builder<AnalysisModel>  $query
     * @return Builder<AnalysisModel>
     */
    public function scopeNamed(Builder $query, string $name): Builder
    {
        return $query->where('name', $name);
    }
}

function builderTopic(): ?ForumTopic
{
    return ForumTopic::query()->withSlug('topic')->orderByDesc('created_at')->first();
}

function instanceAndStaticModelForwarding(): void
{
    AnalysisModel::query()->named('alice')->whereNull('name')->orderBy('name')->exists();
    AnalysisModel::query()->withTrashed()->restore();
    AnalysisModel::query()->onlyTrashed()->restoreOrCreate(['name' => 'alice']);
    AnalysisModel::named('alice')->whereNull('name')->first();
    AnalysisModel::orderBy('name')->first();
}

function restoredModelFromBuilder(): AnalysisModel
{
    return AnalysisModel::query()->onlyTrashed()->restoreOrCreate(['name' => 'alice']);
}

function modelFromStaticScope(): ?AnalysisModel
{
    return AnalysisModel::named('alice')->orderBy('name')->first();
}
