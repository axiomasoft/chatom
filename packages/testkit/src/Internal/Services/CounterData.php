<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Documents\Contracts\MessageNodePayload;

/**
 * Minimal STATEFUL fixture payload for the in-tests `test.counter` extension
 * (Slice 4). It proves the generic stateful tier end-to-end WITHOUT shipping a
 * stateful built-in in core (poll is Slice 7's package): a tiny `{label, count}`
 * snapshot whose `count` is the mutable tally an action handler would advance in
 * Slice 6. Hand-rolled final readonly DTO like LinkCardData — illuminate/* only.
 */
final readonly class CounterData implements MessageNodePayload
{
    public function __construct(
        public string $label,
        public int $count = 0,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            label: is_string($data['label'] ?? null) ? $data['label'] : '',
            count: is_int($data['count'] ?? null) ? $data['count'] : 0,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'count' => $this->count,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:255'],
            'count' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
