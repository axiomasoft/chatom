<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

use AgenTools\Chatom\Nodes\Shape;
use Chatom\Documents\Exceptions\NodePayloadException;

/** Trusted only after ResponseAuthority and the in-process ResponseBinding have both matched. */
final readonly class ResponseIdentity
{
    private function __construct(public string $assistant, public string $session, public string $turn,
        public int $version, public string $state, public ?SourceReference $supersedes) {}

    /**
     * @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        Shape::keys($data, ['assistant_ref', 'session_ref', 'turn_ref', 'response_version', 'state', 'supersedes']);

        if (! is_int($data['response_version']) || $data['response_version'] < 1
            || ! in_array($data['state'], ['final', 'interrupted', 'failed', 'cancelled'], true)
            || ($data['supersedes'] !== null && ! is_array($data['supersedes']))) {
            throw new NodePayloadException('invalid_response');
        }
        $previous = $data['supersedes'] === null ? null : SourceReference::fromArray(Shape::record($data['supersedes']));

        if (($previous instanceof SourceReference && $previous->owner !== 'chatom') || (($data['response_version'] === 1) !== (! $previous instanceof SourceReference))) {
            throw new NodePayloadException('invalid_supersedes');
        }

        return new self(Shape::id($data['assistant_ref']), Shape::id($data['session_ref']), Shape::id($data['turn_ref']),
            $data['response_version'], $data['state'], $previous);
    }

    /**
     * @return array<string, mixed> */
    public function toArray(): array
    {
        return ['assistant_ref' => $this->assistant, 'session_ref' => $this->session, 'turn_ref' => $this->turn,
            'response_version' => $this->version, 'state' => $this->state, 'supersedes' => $this->supersedes?->toArray()];
    }
}
