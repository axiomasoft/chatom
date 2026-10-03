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
    'Models\\Topics\\ForumTopic' => ['Chatom\Forum\Topics\Internal\Models\ForumTopic'],
    'Models\\Taxonomy\\ForumCategory' => ['Chatom\Forum\Taxonomy\Internal\Models\ForumCategory'],
    'Models\\Taxonomy\\ForumTag' => ['Chatom\Forum\Taxonomy\Internal\Models\ForumTag'],
    'Models\\Taxonomy\\ForumTagGroup' => ['Chatom\Forum\Taxonomy\Internal\Models\ForumTagGroup'],
    'Models\\Taxonomy\\ForumTagGroupMember' => ['Chatom\Forum\Taxonomy\Internal\Models\ForumTagGroupMember'],
    'Models\\Taxonomy\\ForumCategoryTagRule' => ['Chatom\Forum\Taxonomy\Internal\Models\ForumCategoryTagRule'],
    'Models\\Taxonomy\\ForumTopicTag' => ['Chatom\Forum\Taxonomy\Internal\Models\ForumTopicTag'],
    'Models\\Votes\\ForumMessageVote' => ['Chatom\Forum\Votes\Internal\Models\ForumMessageVote'],
    'Models\\Votes\\ForumMessageVoteStat' => ['Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat'],

    // Repositories / <Domain>
    'Repositories\\Topics\\ForumTopicReadRepository' => ['Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository'],
    'Repositories\\Topics\\ForumTopicStoreRepository' => ['Chatom\Forum\Topics\Internal\Persistence\ForumTopicStoreRepository'],
    'Repositories\\Taxonomy\\ForumCategoryReadRepository' => ['Chatom\Forum\Taxonomy\Internal\Persistence\ForumCategoryReadRepository'],
    'Repositories\\Taxonomy\\ForumTagReadRepository' => ['Chatom\Forum\Taxonomy\Internal\Persistence\ForumTagReadRepository'],
    'Repositories\\Taxonomy\\ForumCategoryTagRuleReadRepository' => ['Chatom\Forum\Taxonomy\Internal\Persistence\ForumCategoryTagRuleReadRepository'],
    'Repositories\\Taxonomy\\ForumTopicTagStoreRepository' => ['Chatom\Forum\Taxonomy\Internal\Persistence\ForumTopicTagStoreRepository'],
    'Repositories\\Votes\\ForumVoteReadRepository' => ['Chatom\Forum\Votes\Internal\Persistence\ForumVoteReadRepository'],
    'Repositories\\Votes\\ForumVoteStoreRepository' => ['Chatom\Forum\Votes\Internal\Persistence\ForumVoteStoreRepository'],

    // Operation stages / <Domain> (the old Actions: one Authorize and one Persist stage per forum operation)
    'Pipeline\\Topics\\AuthorizeCreateTopic' => ['Chatom\Forum\Topics\Internal\Pipeline\AuthorizeCreateTopic'],
    'Pipeline\\Topics\\PersistCreateTopic' => ['Chatom\Forum\Topics\Internal\Pipeline\PersistCreateTopic'],
    'Pipeline\\Votes\\AuthorizeVote' => ['Chatom\Forum\Votes\Internal\Pipeline\AuthorizeVote'],
    'Pipeline\\Votes\\PersistCastVote' => ['Chatom\Forum\Votes\Internal\Pipeline\PersistCastVote'],

    // Data / <Domain>
    'Data\\Topics\\CreateTopicCommand' => ['Chatom\Forum\Topics\Internal\Data\CreateTopicCommand'],
    'Data\\Votes\\CastVoteCommand' => ['Chatom\Forum\Votes\Internal\Data\CastVoteCommand'],
    'Data\\Votes\\ForumVoteProjection' => ['Chatom\Forum\Votes\Internal\Data\ForumVoteProjection'],
    'Data\\Votes\\ForumVoteTally' => ['Chatom\Forum\Votes\Internal\Data\ForumVoteTally'],

    // Services / <Domain>
    'Services\\Topics\\ForumTopicAuthorization' => ['Chatom\Forum\Topics\Internal\Services\ForumTopicAuthorization'],
    'Services\\Taxonomy\\ForumTagRuleValidator' => ['Chatom\Forum\Taxonomy\Internal\Services\ForumTagRuleValidator'],
    'Services\\Votes\\ForumVoteAuthorization' => ['Chatom\Forum\Votes\Internal\Services\ForumVoteAuthorization'],
    'Services\\Votes\\WilsonScore' => ['Chatom\Forum\Votes\Internal\Services\WilsonScore'],

    // Http\Controllers / <Domain>
    'Http\\Controllers\\Topics\\ForumTopicController' => ['Chatom\Forum\Topics\Internal\Http\Controllers\ForumTopicController'],
    'Http\\Controllers\\Taxonomy\\ForumTaxonomyController' => ['Chatom\Forum\Taxonomy\Internal\Http\Controllers\ForumTaxonomyController'],
    'Http\\Controllers\\Votes\\ForumVoteController' => ['Chatom\Forum\Votes\Internal\Http\Controllers\ForumVoteController'],

    // Http\Requests / <Domain>
    'Http\\Requests\\Topics\\CreateTopicRequest' => ['Chatom\Forum\Topics\Internal\Http\Requests\CreateTopicRequest'],
    'Http\\Requests\\Votes\\CastVoteRequest' => ['Chatom\Forum\Votes\Internal\Http\Requests\CastVoteRequest'],

    // Http\Resources / <Domain>
    'Http\\Resources\\Topics\\ForumTopicResource' => ['Chatom\Forum\Topics\Internal\Http\Resources\ForumTopicResource'],
    'Http\\Resources\\Taxonomy\\ForumCategoryResource' => ['Chatom\Forum\Taxonomy\Internal\Http\Resources\ForumCategoryResource'],
    'Http\\Resources\\Taxonomy\\ForumTagResource' => ['Chatom\Forum\Taxonomy\Internal\Http\Resources\ForumTagResource'],
    'Http\\Resources\\Votes\\ForumPostVote' => ['Chatom\Forum\Votes\Internal\Http\Resources\ForumPostVote'],

    // Enums / <Domain>
    'Enums\\Taxonomy\\ForumTagType' => ['Chatom\Forum\Taxonomy\Internal\Enums\ForumTagType'],
]);

it('places every forum class under its tech-folder/Domain-subfolder namespace', function (string $fqcn): void {
    // PSR-4 resolves the class only if its namespace declaration matches its
    // path: existence here proves namespace ↔ path correspondence post-move.
    expect(class_exists($fqcn) || interface_exists($fqcn) || enum_exists($fqcn))
        ->toBeTrue("Forum class {$fqcn} is missing — relocation broke its namespace ↔ path correspondence.");
})->with('forum_domain_classes');

it('keeps the forum Schema namespace FLAT (no domain subfolder, like core)', function (): void {
    expect(class_exists('Chatom\Forum\Internal\Schema\ForumSchemaComponent'))->toBeTrue()
        ->and(class_exists('Chatom\Forum\Internal\Schema\Steps\V1\CreateMessageVotes'))->toBeTrue();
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
        'Chatom\Forum\Topics\Internal\Actions\CreateTopicAction',
        'Chatom\Forum\Topics\Internal\Actions\AcceptAnswerAction',
        'Chatom\Forum\Votes\Internal\Actions\CastVoteAction',
        'Chatom\Forum\Moderation\Internal\Actions\HidePostAction',
        'Chatom\Forum\ReadState\Internal\Actions\MarkTopicReadAction',
        'Chatom\Forum\Subscriptions\Internal\Actions\SetSubscriptionAction',
        'Chatom\Forum\Services\WilsonScore',
        'Chatom\Forum\Enums\ForumTagType',
    ];

    foreach ($flatLeftovers as $stale) {
        expect(class_exists($stale) || interface_exists($stale) || enum_exists($stale))
            ->toBeFalse("Stale flat-namespace class {$stale} still resolves — relocation left a duplicate.");
    }
});
