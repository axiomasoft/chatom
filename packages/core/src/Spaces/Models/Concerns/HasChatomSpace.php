<?php

declare(strict_types=1);

namespace Chatom\Spaces\Models\Concerns;

use Chatom\Attributes\Spi;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Eloquent\Model;

/**
 * Makes a concrete per-space model space-aware (D13).
 *
 * A default-space model (Chatom\Models\*) resolves its table through
 * Support\Config (the shared chatom_* schema) and its key strategy through the
 * global chatom.ids.default. That is correct for the shipped messenger, but a
 * PREFIXED space (e.g. crm_chat_*) needs CONCRETE per-space models so a queued
 * job / broadcast / Scout rehydrate to the right table — not a runtime $table
 * footgun.
 *
 * A consumer model opts in by declaring the space and entity it belongs to:
 *
 *     final class DemoMessage extends Chatom\Messages\Models\Message
 *     {
 *         use HasChatomSpace;
 *
 *         protected string $chatomSpace = 'demo';
 *         protected string $chatomEntity = 'messages';
 *     }
 *
 * Then getTable() resolves to app(SpaceRegistry)->get('demo')->table('messages')
 * (e.g. demo_chat_messages) and the key strategy comes from the same space via
 * idStrategyKey(), overriding HasChatomKey's global default. Base models do NOT
 * use this concern, so their behaviour — and the Unit 4 tests — are untouched.
 *
 * The host model already declares $chatomEntity; this concern reads it. When a
 * space is not declared (empty string) the concern is inert and behaviour falls
 * back to the inherited default-space resolution.
 *
 * @mixin Model
 *
 * @property string $chatomSpace
 * @property string $chatomEntity
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
trait HasChatomSpace
{
    /**
     * The base entity keys whose per-space tables carry the `space` discriminator
     * column (SpaceTablesBuilder adds it to channels + messages only, NOT members/
     * reactions/etc.). Only these models self-stamp the discriminator.
     */
    private const SPACE_DISCRIMINATOR_ENTITIES = ['channels', 'messages'];

    /**
     * Stamp the space discriminator on a per-space row at construction (Eloquent calls
     * initialize{Trait} for each booted trait). The channels and messages tables carry
     * a `space` column defaulting to 'default'; a per-space concrete model of those
     * entities must instead self-identify with its declared space so the space-aware
     * read paths (membership, ChannelPolicy::spaceOf, history) resolve the row against
     * the RIGHT per-space tables. Without this a forum_channels row would persist
     * space='default' and the view policy would look its membership up in the default
     * member table (a false 403). Inert when no space is declared, and only for the
     * entities whose table actually has the column.
     */
    public function initializeHasChatomSpace(): void
    {
        $space = $this->chatomSpaceName();

        if ($space === '') {
            return;
        }

        if (! in_array($this->chatomEntityKey(), self::SPACE_DISCRIMINATOR_ENTITIES, strict: true)) {
            return;
        }

        $this->setAttribute('space', $space);
    }

    /**
     * Resolve the physical table from the space's table map (D3) instead of the
     * shared default-space config. Falls back to the parent resolution when no
     * space is declared.
     */
    public function getTable(): string
    {
        if ($this->chatomSpaceName() === '') {
            return parent::getTable();
        }

        return $this->chatomSpace()->table($this->chatomEntityKey());
    }

    /** Route the model's queries to the same connection as its space table. */
    public function getConnectionName(): ?string
    {
        if ($this->chatomSpaceName() === '') {
            return parent::getConnectionName();
        }

        return $this->chatomSpace()->connectionName();
    }

    /**
     * Resolve the key strategy from the declared space (D6/D13) so the per-space
     * model uses the space's uuid7|ulid|bigint, not the global default. Falls
     * back to the parent (global) strategy when no space is declared.
     */
    protected function chatomIdStrategyKey(): string
    {
        if ($this->chatomSpaceName() === '') {
            return parent::chatomIdStrategyKey();
        }

        return $this->chatomSpace()->idStrategyKey();
    }

    /**
     * The resolved Space value object for this model's declared space.
     */
    protected function chatomSpace(): Space
    {
        return app(SpaceRegistry::class)->get($this->chatomSpaceName());
    }

    /**
     * The declared space name, or an empty string when none is set (concern is
     * inert).
     */
    protected function chatomSpaceName(): string
    {
        return property_exists($this, 'chatomSpace') ? $this->chatomSpace : '';
    }

    /**
     * The base entity key this model maps to (channels|members|messages|
     * reactions|pins|mentions), used to look up the space table.
     */
    protected function chatomEntityKey(): string
    {
        return property_exists($this, 'chatomEntity') ? $this->chatomEntity : '';
    }
}
