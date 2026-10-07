<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Models;

use Chatom\Attachments\Models\Attachment;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/**
 * Per-space attachment model for the forum space (D13).
 *
 * A thin CONCRETE subclass: HasChatomSpace resolves getTable() to the forum
 * space's "attachments" table (forum_attachments) and the space's id strategy, so
 * an attachment on a forum post lands in the isolated table — never a runtime
 * $table footgun.
 */
final class ForumAttachment extends Attachment
{
    use HasChatomSpace;

    protected string $chatomEntity = 'attachments';

    /**
     * Read the space name from config('chatom-forum.space') — the single source the provider
     * and side-table migrations also read — so renaming the forum space re-points this
     * concrete model to the right {space}_* table. 'default' fails fast in the provider.
     */
    protected function chatomSpaceName(): string
    {
        return resolve(ForumSettings::class)->space;
    }
}
