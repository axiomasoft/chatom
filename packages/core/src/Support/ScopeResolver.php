<?php

declare(strict_types=1);

namespace Chatom\Support;

use Chatom\Configuration\RuntimeDefinitions;
use Chatom\Exceptions\Panels\UnknownPanelException;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * One panel-resolution path for HTTP and PHP (P03.4). Unknown panel ids never
 * fall back to `default`. An omitted selector names the default panel explicitly.
 */
final readonly class ScopeResolver
{
    public function __construct(
        private PanelRegistry $panels,
        private RuntimeDefinitions $definitions,
    ) {}

    /**
     * Resolve a panel id from an untrusted selector. Null/empty means the
     * compiled `default` panel, not a missing lookup that silently substitutes.
     *
     * @throws UnknownPanelException
     */
    public function requirePanel(?string $panel): string
    {
        $id = ($panel === null || $panel === '') ? 'default' : $panel;

        if (! $this->panels->has($id)) {
            throw new UnknownPanelException("Unknown chatom panel [{$id}].");
        }

        return $id;
    }

    public function panel(?string $panel): Panel
    {
        return $this->panels->get($this->requirePanel($panel));
    }

    /**
     * Panel id stamped on a persisted row. A missing discriminator is the default
     * panel's own rows; an unknown name fails closed.
     *
     * @throws UnknownPanelException
     */
    public function panelIdFromModel(Model $model): string
    {
        $name = $model->getAttribute('panel');

        if (! is_string($name) || $name === '') {
            $name = 'default';
        }

        return $this->requirePanel($name);
    }

    public function panelFromModel(Model $model): Panel
    {
        return $this->panels->get($this->panelIdFromModel($model));
    }

    /**
     * Untrusted HTTP selector. Unknown ids throw before any model lookup.
     *
     * @throws UnknownPanelException
     */
    public function fromRequest(Request $request): string
    {
        $panel = $request->input('panel');

        return $this->requirePanel(is_string($panel) ? $panel : null);
    }

    public function digest(): string
    {
        return $this->definitions->digest;
    }

    /**
     * A distributed cache/rate-limit key that cannot collide across panel or
     * definition generation.
     */
    public function cacheKey(string $namespace, string $panelId, string ...$parts): string
    {
        return implode(':', [
            'chatom',
            $namespace,
            $this->digest(),
            $this->requirePanel($panelId),
            ...$parts,
        ]);
    }

    public function identity(string $panelId, string $actorId, ?string $channelId = null, ?string $objectId = null): ScopeIdentity
    {
        return new ScopeIdentity(
            panelId: $this->requirePanel($panelId),
            actorId: $actorId,
            definitionDigest: $this->digest(),
            channelId: $channelId,
            objectId: $objectId,
        );
    }
}
