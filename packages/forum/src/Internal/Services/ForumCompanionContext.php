<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Services;

use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Forum\Exceptions\ForumSpaceMisconfiguredException;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;

/**
 * Forum sidecar tables are one physical set per connection, bound to the
 * configured forum space (D23 DATA-SPACE). A second dedicated space that claims
 * the same companion table name on that connection fails before a write.
 * Distinct connections may reuse the name.
 */
final class ForumCompanionContext
{
    public function __construct(private readonly ?SpaceDefinitions $registry = null) {}

    public function space(): Space
    {
        return ($this->registry ?? app(SpaceDefinitions::class))->get(SpaceId::from(app(ForumSettings::class)->space));
    }

    /**
     * @param  iterable<Space>  $spaces
     */
    public function assertSingleContext(iterable $spaces, ?string $forumSpaceId = null): void
    {
        $forumSpaceId ??= app(ForumSettings::class)->space;
        $owners = [];

        foreach ($spaces as $space) {
            if ($space->aliasOfId() !== null) {
                continue;
            }

            $ownsCompanion = $space->getId() === $forumSpaceId
                || $this->claimsCompanionTable($space);

            if (! $ownsCompanion) {
                continue;
            }

            $key = $space->connectionName().'|'.ForumTopic::TABLE;

            if (isset($owners[$key])) {
                throw ForumSpaceMisconfiguredException::sharedCompanionTable(
                    spaceId: $space->getId(),
                    otherId: $owners[$key],
                    table: ForumTopic::TABLE,
                );
            }

            $owners[$key] = $space->getId();
        }
    }

    private function claimsCompanionTable(Space $space): bool
    {
        try {
            return $space->table('forum_topics') === ForumTopic::TABLE;
        } catch (FrozenDefinitionException) {
            return false;
        }
    }
}
