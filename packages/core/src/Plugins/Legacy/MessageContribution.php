<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Panel;
use Illuminate\Http\Request;

/** @internal Temporary seam; replaced by the plugin registrar. */
interface MessageContribution
{
    public function key(): string;

    /** @return array<string, mixed> */
    public function sendRules(): array;

    public function contentKey(): string;

    /**
     * @param  array<string, mixed>  $validated
     * @return list<object>
     */
    public function fromValidated(array $validated): array;

    /** @return list<string> */
    public function eagerLoads(Panel $panel): array;

    /** @return array<string, mixed> */
    public function resourceFields(Message $message, Request $request): array;
}
