<?php

declare(strict_types=1);

/**
 * Pins the forum-R-restructure slice (pure relocation, no behavior change):
 * every forum class lives under tech-folder/Domain-subfolder per the canonical
 * core convention, its namespace MATCHES its path (PSR-4 resolves it), and the
 * Schema/ folder stays FLAT (no domain subfolder), exactly like packages/core.
 *
 * This is a structural net: a regression that moves a class out of its domain
 * subfolder, leaves a stale flat-namespace duplicate, or buries Schema under a
 * subfolder breaks these assertions before it can reach a behavior test.
 */
dataset('forum_domain_classes', [
    // Models / <Domain>
    'Models\\Topics\\ForumTopic' => ['Chatom\Forum\Models\Topics\ForumTopic'],
    'Models\\Taxonomy\\ForumCategory' => ['Chatom\Forum\Models\Taxonomy\ForumCategory'],
    'Models\\Taxonomy\\ForumTag' => ['Chatom\Forum\Models\Taxonomy\ForumTag'],
    'Models\\Taxonomy\\ForumTagGroup' => ['Chatom\Forum\Models\Taxonomy\ForumTagGroup'],
    'Models\\Taxonomy\\ForumTagGroupMember' => ['Chatom\Forum\Models\Taxonomy\ForumTagGroupMember'],
    'Models\\Taxonomy\\ForumCategoryTagRule' => ['Chatom\Forum\Models\Taxonomy\ForumCategoryTagRule'],
    'Models\\Taxonomy\\ForumTopicTag' => ['Chatom\Forum\Models\Taxonomy\ForumTopicTag'],
    'Models\\Votes\\ForumMessageVote' => ['Chatom\Forum\Models\Votes\ForumMessageVote'],
    'Models\\Votes\\ForumMessageVoteStat' => ['Chatom\Forum\Models\Votes\ForumMessageVoteStat'],

    // Repositories / <Domain>
    'Repositories\\Topics\\ForumTopicReadRepository' => ['Chatom\Forum\Repositories\Topics\ForumTopicReadRepository'],
    'Repositories\\Topics\\ForumTopicStoreRepository' => ['Chatom\Forum\Repositories\Topics\ForumTopicStoreRepository'],
    'Repositories\\Taxonomy\\ForumCategoryReadRepository' => ['Chatom\Forum\Repositories\Taxonomy\ForumCategoryReadRepository'],
    'Repositories\\Taxonomy\\ForumTagReadRepository' => ['Chatom\Forum\Repositories\Taxonomy\ForumTagReadRepository'],
    'Repositories\\Taxonomy\\ForumCategoryTagRuleReadRepository' => ['Chatom\Forum\Repositories\Taxonomy\ForumCategoryTagRuleReadRepository'],
    'Repositories\\Taxonomy\\ForumTopicTagStoreRepository' => ['Chatom\Forum\Repositories\Taxonomy\ForumTopicTagStoreRepository'],
    'Repositories\\Votes\\ForumVoteReadRepository' => ['Chatom\Forum\Repositories\Votes\ForumVoteReadRepository'],
    'Repositories\\Votes\\ForumVoteStoreRepository' => ['Chatom\Forum\Repositories\Votes\ForumVoteStoreRepository'],

    // Actions / <Domain>
    'Actions\\Topics\\CreateTopicAction' => ['Chatom\Forum\Actions\Topics\CreateTopicAction'],
    'Actions\\Votes\\CastVoteAction' => ['Chatom\Forum\Actions\Votes\CastVoteAction'],

    // Data / <Domain>
    'Data\\Topics\\CreateTopicCommand' => ['Chatom\Forum\Data\Topics\CreateTopicCommand'],
    'Data\\Votes\\CastVoteCommand' => ['Chatom\Forum\Data\Votes\CastVoteCommand'],
    'Data\\Votes\\ForumVoteProjection' => ['Chatom\Forum\Data\Votes\ForumVoteProjection'],
    'Data\\Votes\\ForumVoteTally' => ['Chatom\Forum\Data\Votes\ForumVoteTally'],

    // Services / <Domain>
    'Services\\Topics\\ForumTopicAuthorization' => ['Chatom\Forum\Services\Topics\ForumTopicAuthorization'],
    'Services\\Taxonomy\\ForumTagRuleValidator' => ['Chatom\Forum\Services\Taxonomy\ForumTagRuleValidator'],
    'Services\\Votes\\ForumVoteAuthorization' => ['Chatom\Forum\Services\Votes\ForumVoteAuthorization'],
    'Services\\Votes\\WilsonScore' => ['Chatom\Forum\Services\Votes\WilsonScore'],

    // Http\Controllers / <Domain>
    'Http\\Controllers\\Topics\\ForumTopicController' => ['Chatom\Forum\Http\Controllers\Topics\ForumTopicController'],
    'Http\\Controllers\\Taxonomy\\ForumTaxonomyController' => ['Chatom\Forum\Http\Controllers\Taxonomy\ForumTaxonomyController'],
    'Http\\Controllers\\Votes\\ForumVoteController' => ['Chatom\Forum\Http\Controllers\Votes\ForumVoteController'],

    // Http\Requests / <Domain>
    'Http\\Requests\\Topics\\CreateTopicRequest' => ['Chatom\Forum\Http\Requests\Topics\CreateTopicRequest'],
    'Http\\Requests\\Votes\\CastVoteRequest' => ['Chatom\Forum\Http\Requests\Votes\CastVoteRequest'],

    // Http\Resources / <Domain>
    'Http\\Resources\\Topics\\ForumTopicResource' => ['Chatom\Forum\Http\Resources\Topics\ForumTopicResource'],
    'Http\\Resources\\Taxonomy\\ForumCategoryResource' => ['Chatom\Forum\Http\Resources\Taxonomy\ForumCategoryResource'],
    'Http\\Resources\\Taxonomy\\ForumTagResource' => ['Chatom\Forum\Http\Resources\Taxonomy\ForumTagResource'],
    'Http\\Resources\\Votes\\ForumPostVote' => ['Chatom\Forum\Http\Resources\Votes\ForumPostVote'],

    // Enums / <Domain>
    'Enums\\Taxonomy\\ForumTagType' => ['Chatom\Forum\Enums\Taxonomy\ForumTagType'],
]);

it('places every forum class under its tech-folder/Domain-subfolder namespace', function (string $fqcn): void {
    // PSR-4 resolves the class only if its namespace declaration matches its
    // path: existence here proves namespace ↔ path correspondence post-move.
    expect(class_exists($fqcn) || interface_exists($fqcn) || enum_exists($fqcn))
        ->toBeTrue("Forum class {$fqcn} is missing — relocation broke its namespace ↔ path correspondence.");
})->with('forum_domain_classes');

it('keeps the forum Schema namespace FLAT (no domain subfolder, like core)', function (): void {
    expect(class_exists('Chatom\Forum\Schema\ForumTables'))->toBeTrue()
        ->and(class_exists('Chatom\Forum\Schema\ForumVoteTables'))->toBeTrue();
});

it('keeps the ForumServiceProvider at the package src root namespace', function (): void {
    expect(class_exists('Chatom\Forum\ForumServiceProvider'))->toBeTrue();
});

it('leaves no forum class in a flat tech-folder namespace after the relocation', function (): void {
    // These flat FQCNs were the pre-move locations. None must resolve anymore;
    // a survivor means a stale duplicate or an un-moved class.
    $flatLeftovers = [
        'Chatom\Forum\Models\ForumTopic',
        'Chatom\Forum\Models\ForumCategory',
        'Chatom\Forum\Models\ForumMessageVote',
        'Chatom\Forum\Repositories\ForumTopicReadRepository',
        'Chatom\Forum\Actions\CreateTopicAction',
        'Chatom\Forum\Actions\CastVoteAction',
        'Chatom\Forum\Services\WilsonScore',
        'Chatom\Forum\Enums\ForumTagType',
    ];

    foreach ($flatLeftovers as $stale) {
        expect(class_exists($stale) || interface_exists($stale) || enum_exists($stale))
            ->toBeFalse("Stale flat-namespace class {$stale} still resolves — relocation left a duplicate.");
    }
});
