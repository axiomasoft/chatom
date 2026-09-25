<?php

declare(strict_types=1);

namespace Chatom\Models\Concerns;

use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Illuminate\Database\Eloquent\Model;

/**
 * Makes a concrete per-panel model panel-aware (D13).
 *
 * A default-panel model (Chatom\Models\*) resolves its table through
 * Support\Config (the shared chatom_* schema) and its key strategy through the
 * global chatom.ids.default. That is correct for the shipped messenger, but a
 * PREFIXED panel (e.g. crm_chat_*) needs CONCRETE per-panel models so a queued
 * job / broadcast / Scout rehydrate to the right table — not a runtime $table
 * footgun.
 *
 * A consumer model opts in by declaring the panel and entity it belongs to:
 *
 *     final class DemoMessage extends Chatom\Models\Messages\Message
 *     {
 *         use HasChatomPanel;
 *
 *         protected string $chatomPanel = 'demo';
 *         protected string $chatomEntity = 'messages';
 *     }
 *
 * Then getTable() resolves to app(PanelRegistry)->get('demo')->table('messages')
 * (e.g. demo_chat_messages) and the key strategy comes from the same panel via
 * idStrategyKey(), overriding HasChatomKey's global default. Base models do NOT
 * use this concern, so their behaviour — and the Unit 4 tests — are untouched.
 *
 * The host model already declares $chatomEntity; this concern reads it. When a
 * panel is not declared (empty string) the concern is inert and behaviour falls
 * back to the inherited default-panel resolution.
 *
 * @mixin Model
 *
 * @property string $chatomPanel
 * @property string $chatomEntity
 */
trait HasChatomPanel
{
    /**
     * The base entity keys whose per-panel tables carry the `panel` discriminator
     * column (PanelTablesBuilder adds it to channels + messages only, NOT members/
     * reactions/etc.). Only these models self-stamp the discriminator.
     */
    private const PANEL_DISCRIMINATOR_ENTITIES = ['channels', 'messages'];

    /**
     * Stamp the panel discriminator on a per-panel row at construction (Eloquent calls
     * initialize{Trait} for each booted trait). The channels and messages tables carry
     * a `panel` column defaulting to 'default'; a per-panel concrete model of those
     * entities must instead self-identify with its declared panel so the panel-aware
     * read paths (membership, ChannelPolicy::panelOf, history) resolve the row against
     * the RIGHT per-panel tables. Without this a forum_channels row would persist
     * panel='default' and the view policy would look its membership up in the default
     * member table (a false 403). Inert when no panel is declared, and only for the
     * entities whose table actually has the column.
     */
    public function initializeHasChatomPanel(): void
    {
        $panel = $this->chatomPanelName();

        if ($panel === '') {
            return;
        }

        if (! in_array($this->chatomEntityKey(), self::PANEL_DISCRIMINATOR_ENTITIES, strict: true)) {
            return;
        }

        $this->setAttribute('panel', $panel);
    }

    /**
     * Resolve the physical table from the panel's table map (D3) instead of the
     * shared default-panel config. Falls back to the parent resolution when no
     * panel is declared.
     */
    public function getTable(): string
    {
        if ($this->chatomPanelName() === '') {
            return parent::getTable();
        }

        return $this->chatomPanel()->table($this->chatomEntityKey());
    }

    /** Route the model's queries to the same connection as its panel table. */
    public function getConnectionName(): ?string
    {
        if ($this->chatomPanelName() === '') {
            return parent::getConnectionName();
        }

        return $this->chatomPanel()->connectionName();
    }

    /**
     * Resolve the key strategy from the declared panel (D6/D13) so the per-panel
     * model uses the panel's uuid7|ulid|bigint, not the global default. Falls
     * back to the parent (global) strategy when no panel is declared.
     */
    protected function chatomIdStrategyKey(): string
    {
        if ($this->chatomPanelName() === '') {
            return parent::chatomIdStrategyKey();
        }

        return $this->chatomPanel()->idStrategyKey();
    }

    /**
     * The resolved Panel value object for this model's declared panel.
     */
    protected function chatomPanel(): Panel
    {
        return app(PanelRegistry::class)->get($this->chatomPanelName());
    }

    /**
     * The declared panel name, or an empty string when none is set (concern is
     * inert).
     */
    protected function chatomPanelName(): string
    {
        return property_exists($this, 'chatomPanel') ? $this->chatomPanel : '';
    }

    /**
     * The base entity key this model maps to (channels|members|messages|
     * reactions|attachments|pins|mentions), used to look up the panel table.
     */
    protected function chatomEntityKey(): string
    {
        return property_exists($this, 'chatomEntity') ? $this->chatomEntity : '';
    }
}
