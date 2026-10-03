<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Contracts\NodeUpgrader;

final readonly class ContractPayload implements MessageNodePayload
{
    public function __construct(private array $data) {}

    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public function rules(): array
    {
        return ['label' => ['required', 'string']];
    }
}

class ContractCodec implements NodeCodec
{
    public function decode(array $data): MessageNodePayload
    {
        return ContractPayload::fromArray($data);
    }

    public function encode(MessageNodePayload $payload): array
    {
        return $payload->toArray();
    }
}

final class BrokenCodecNode extends ContractCodec
{
    public function encode(MessageNodePayload $payload): array
    {
        return [];
    }
}

final readonly class PermissivePayload implements MessageNodePayload
{
    public function __construct(private array $data) {}

    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public function rules(): array
    {
        return [];
    }
}

final class PermissiveCodec extends ContractCodec
{
    public function decode(array $data): MessageNodePayload
    {
        return PermissivePayload::fromArray($data);
    }
}

final class BrokenUpgrade implements NodeUpgrader
{
    public function from(): int
    {
        return 1;
    }

    public function upgrade(array $data): array
    {
        return $data;
    }
}

final class CorrectUpgrade implements NodeUpgrader
{
    public function from(): int
    {
        return 1;
    }

    public function upgrade(array $data): array
    {
        return ['label' => $data['oldLabel']];
    }
}
