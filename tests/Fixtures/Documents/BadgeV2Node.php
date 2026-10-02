<?php

declare(strict_types=1);

namespace Acme\Badge {
    use Chatom\Documents\Contracts\MessageNodePayload;
    use Chatom\Documents\Contracts\NodeCodec;
    use Chatom\Documents\Contracts\NodeUpgrader;
    use Chatom\Documents\Exceptions\NodePayloadException;
    use Chatom\Documents\NodeDefinition;
    use RuntimeException;

    /** The worked example of §Ex-7: `acme.badge` is at version 2; version 1 called the title `label`. */
    final readonly class BadgeData implements MessageNodePayload
    {
        public function __construct(public string $title) {}

        public static function fromArray(array $data): self
        {
            return new self(is_string($data['title'] ?? null) ? $data['title'] : '');
        }

        public function toArray(): array
        {
            return ['title' => $this->title];
        }

        public function rules(): array
        {
            return ['title' => ['required', 'string', 'max:40']];
        }
    }

    final class BadgeCodec implements NodeCodec
    {
        public function decode(array $data): MessageNodePayload
        {
            if (! array_key_exists('title', $data)) {
                throw new NodePayloadException('title_missing', 'title');
            }

            return BadgeData::fromArray($data);
        }

        public function encode(MessageNodePayload $payload): array
        {
            return $payload->toArray();
        }
    }

    final class BadgeV1ToV2 implements NodeUpgrader
    {
        public function from(): int
        {
            return 1;
        }

        public function upgrade(array $data): array
        {
            $data['title'] = $data['label'] ?? '';
            unset($data['label']);

            return $data;
        }
    }

    /** Two steps that record their order, to prove the chain runs from the stored version upwards. */
    final class StepOne implements NodeUpgrader
    {
        public function from(): int
        {
            return 1;
        }

        public function upgrade(array $data): array
        {
            return [...$data, 'steps' => [...($data['steps'] ?? []), 'one']];
        }
    }

    final class StepTwo implements NodeUpgrader
    {
        public function from(): int
        {
            return 2;
        }

        public function upgrade(array $data): array
        {
            return [...$data, 'steps' => [...($data['steps'] ?? []), 'two']];
        }
    }

    /** Upgrades like BadgeV1ToV2 but grows the data by 900 bytes. */
    final class GrowingUpgrader implements NodeUpgrader
    {
        public function from(): int
        {
            return 1;
        }

        public function upgrade(array $data): array
        {
            return [...(new BadgeV1ToV2)->upgrade($data), 'pad' => str_repeat('x', 900)];
        }
    }

    final class BrokenUpgrader implements NodeUpgrader
    {
        public function from(): int
        {
            return 1;
        }

        public function upgrade(array $data): array
        {
            throw new RuntimeException('boom');
        }
    }

    final class BadgeNode
    {
        public const string SLUG = 'acme.badge';

        public static function definition(): NodeDefinition
        {
            return NodeDefinition::make(self::SLUG)->version(2)->codec(BadgeCodec::class)->upgraders(BadgeV1ToV2::class);
        }

        /** The `extension` node as a client stores it at the given version. */
        public static function node(int $version, string $instanceId = 'badge-1', string $title = 'Gold'): array
        {
            return [
                'type' => 'extension',
                'attrs' => [
                    'ext' => self::SLUG,
                    'instanceId' => $instanceId,
                    'version' => $version,
                    'fallbackText' => '[badge] '.$title,
                    'data' => $version === 1 ? ['label' => $title] : ['title' => $title],
                ],
            ];
        }
    }
}
