<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Illuminate\Support\Collection;

/**
 * Full-text indexing and search over message bodies. Database driver by
 * default; Manticore/Meilisearch implementations are swappable. Works on
 * scalar identifiers — it must not depend on Eloquent models.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SearchDriver
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function indexMessage(string $channelId, string $messageId, string $body, array $meta = []): void;

    public function deleteMessage(string $messageId): void;

    /**
     * @return Collection<int, mixed>
     */
    public function search(string $channelId, string $query, int $limit = 20): Collection;
}
