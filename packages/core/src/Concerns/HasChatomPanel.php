<?php

declare(strict_types=1);

namespace Chatom\Concerns;

use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Illuminate\Database\Eloquent\Model;

/**
 * Makes a concrete per-panel model panel-aware (D13).
 *
 * A default-panel model (the domain base models, e.g. Chatom\Messages\Message)
 * resolves its table through
 * Support\Config (the shared chatom_* schema) and its key strategy through the
 * global chatom.ids.default. That is correct for the shipped messenger, but a
 * PREFIXED panel (e.g. crm_chat_*) needs CONCRETE per-panel models so a queued
 * job / broadcast / Scout rehydrate to the right table — not a runtime $table
 * footgun.
 *
 * A consumer model opts in by declaring the panel and entity it belongs to:
 *
 *     final class DemoMessage extends Chatom\Messages\Message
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
