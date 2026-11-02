<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Platform;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\Contracts\TenantMapping;
use AgenTools\Chatom\Data\InvalidationReceipt;
use AgenTools\Chatom\Data\SourceInvalidation;
use AgenToolsPlatform\Core\Common\IntegrityConflict;
use AgenToolsPlatform\Core\Common\PayloadHash;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Delivery\DeliveryRepository;
use Closure;
use Throwable;

/** Source fencing only. Derived storage cleanup requires its actual storage owner. */
final readonly class PostgresSourceInvalidator implements SourceInvalidator
{
    /** @param Closure(SourceInvalidation):ExecutionContext $context Trusted cleanup authority, including after purge. */
    public function __construct(private DeliveryRepository $deliveries, private Closure $context,
        private ?TenantMapping $tenants = null) {}

    public function invalidate(SourceInvalidation $invalidation): InvalidationReceipt
    {
        if ($invalidation->dependency !== 'source') {
            throw new BridgeFailure('OWNER_CLEANUP_UNAVAILABLE');
        }

        try {
            $context = ($this->context)($invalidation);

            if (! ($this->tenants?->matches($invalidation->tenant, $context)
                ?? $context->identity->tenant->value === $invalidation->tenant)) {
                throw new BridgeFailure('OWNER_INPUT_BINDING_INVALID');
            }
            $source = new Ref($context->identity->tenant, 'chatom:source:'.BridgeKeys::hash([
                'space' => $invalidation->space->value, 'source' => $invalidation->source->toArray()]));
            $this->deliveries->closeSource($context, $source, $invalidation->watermark,
                $invalidation->key(), new PayloadHash('sha-256:'.$invalidation->hash()));

            return new InvalidationReceipt($invalidation->key(), $invalidation->hash(), $invalidation->watermark,
                true, true, 'owner:source:'.$invalidation->key());
        } catch (IntegrityConflict) {
            throw new BridgeFailure('INVALIDATION_PAYLOAD_CONFLICT');
        } catch (BridgeFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new BridgeFailure('OWNER_INVALIDATION_UNAVAILABLE');
        }
    }
}
