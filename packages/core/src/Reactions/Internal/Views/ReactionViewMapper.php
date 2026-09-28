<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Views;

use Chatom\Reactions\Data\ReactionView;

final class ReactionViewMapper
{
    /**
     * @param  array<string, int|array{count?: int, me?: bool}>  $summary
     * @return list<ReactionView>
     */
    public function summary(array $summary): array
    {
        $views = [];
        foreach ($summary as $emoji => $entry) {
            $views[] = new ReactionView(
                emoji: $emoji,
                count: is_array($entry) ? (int) ($entry['count'] ?? 0) : (int) $entry,
                reactedByViewer: is_array($entry) && (bool) ($entry['me'] ?? false),
            );
        }

        return $views;
    }
}
