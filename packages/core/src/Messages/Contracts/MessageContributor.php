<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Space;
use Illuminate\Http\Request;

/** Contributes send rules, payload objects, eager loads and wire fields of a plugin to messages.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MessageContributor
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
    public function eagerLoads(Space $space): array;

    /** @return array<string, mixed> */
    public function viewFields(Message $message): array;

    /** @return array<string, mixed> */
    public function resourceFields(Message $message, Request $request): array;
}
