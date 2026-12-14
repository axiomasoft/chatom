<?php

declare(strict_types=1);

namespace Acme\A {
    use Chatom\Documents\Contracts\ExtensionHandlerV2;
    use Chatom\Documents\Contracts\MessageNodePayload;
    use Chatom\Documents\Contracts\NodeCodec;
    use Chatom\Documents\Contracts\NodeStateStore;
    use Chatom\Documents\Contracts\NodeUpgrader;
    use Chatom\Documents\Data\ExtensionActionResult;
    use Chatom\Documents\Data\NodeActionContext;
    use Chatom\Documents\Data\NodeActionProjection;
    use Chatom\Documents\Data\NodeActionReadContext;
    use Chatom\Documents\Data\NodeStateKey;
    use Chatom\Documents\Data\NodeStateReadBatch;
    use Chatom\Documents\Data\NodeStateReconciliation;
    use Chatom\Documents\Data\NodeStateWrite;
    use Chatom\Schema\Contracts\SchemaComponent;
    use Chatom\Schema\Data\SchemaSpace;

    final readonly class NodePayload implements MessageNodePayload
    {
        public static function fromArray(array $data): self
        {
            return new self;
        }

        public function toArray(): array
        {
            return [];
        }

        public function rules(): array
        {
            return [];
        }
    }

    final class OkCodec implements NodeCodec
    {
        public function decode(array $data): MessageNodePayload
        {
            return NodePayload::fromArray($data);
        }

        public function encode(MessageNodePayload $payload): array
        {
            return [];
        }
    }

    final class CodecNeedsArguments implements NodeCodec
    {
        public function __construct(public string $required) {}

        public function decode(array $data): MessageNodePayload
        {
            return NodePayload::fromArray($data);
        }

        public function encode(MessageNodePayload $payload): array
        {
            return [];
        }
    }

    abstract class FromStep implements NodeUpgrader
    {
        abstract public function from(): int;

        public function upgrade(array $data): array
        {
            return $data;
        }
    }

    final class Up1 extends FromStep
    {
        public function from(): int
        {
            return 1;
        }
    }

    final class Up2 extends FromStep
    {
        public function from(): int
        {
            return 2;
        }
    }

    final class Up3 extends FromStep
    {
        public function from(): int
        {
            return 3;
        }
    }

    final class UpgraderNeedsArguments extends FromStep
    {
        public function __construct(public int $required) {}

        public function from(): int
        {
            return 1;
        }
    }

    final class NotACodec {}

    final class NotAHandler {}

    final class NotAnUpgrader {}

    final class NodeHandler implements ExtensionHandlerV2
    {
        public function handle(NodeActionContext $context): ExtensionActionResult
        {
            return new ExtensionActionResult(false, [], [], null);
        }

        public function projectAction(NodeActionReadContext $context): NodeActionProjection
        {
            return new NodeActionProjection([], [], null);
        }
    }

    final class StateStore implements NodeStateStore
    {
        public function persist(NodeStateWrite $write): void {}

        public function reconcile(NodeStateReconciliation $reconciliation): void {}

        public function exists(NodeStateKey $key): bool
        {
            return false;
        }

        public function readMany(NodeStateReadBatch $batch): array
        {
            return [];
        }
    }

    final class BadgeSchema implements SchemaComponent
    {
        public function id(): string
        {
            return 'badge';
        }

        public function tables(): array
        {
            return [];
        }

        public function steps(): array
        {
            return [];
        }

        public function dependsOn(): array
        {
            return [];
        }

        public function appliesTo(SchemaSpace $space): bool
        {
            return true;
        }
    }
}

namespace Acme\B {
    use Chatom\Documents\Contracts\MessageNodePayload;
    use Chatom\Documents\Contracts\NodeCodec;
    use Chatom\Documents\Internal\LinkCardCodec;

    /** A codec outside the namespace root of plugin acme.a. */
    final class ForeignCodec implements NodeCodec
    {
        public function decode(array $data): MessageNodePayload
        {
            return (new LinkCardCodec)->decode($data);
        }

        public function encode(MessageNodePayload $payload): array
        {
            return [];
        }
    }
}
