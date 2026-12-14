<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Platform;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\TenantMapping;
use AgenTools\Chatom\Data\InboxAcceptance;
use AgenTools\Chatom\Data\IncomingInput;
use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\IntegrityConflict;
use AgenToolsPlatform\Core\Common\SourceIdentity;
use AgenToolsPlatform\Core\Security\TrustedInput;
use AgenToolsPlatform\Postgres\Inbox\IntakeRepository;
use Closure;
use Throwable;

/** Optional PostgreSQL intake adapter; no default host mapping or dependency installation. */
final readonly class PostgresInbox implements IncomingInbox
{
    /**
     * @param  Closure(IncomingInput): IntakeContext  $prepare
     */
    public function __construct(
        private IntakeRepository $intake,
        private CanonicalHasher $hasher,
        private Closure $prepare,
        private ?TenantMapping $tenants = null,
    ) {}

    public function accept(IncomingInput $input): InboxAcceptance
    {
        try {
            $binding = $this->validatedBinding($input);

            $source = new SourceIdentity($binding->instance, 'chatom.initial.v1', $input->key());
            $trusted = new TrustedInput($binding->execution, $source, $binding->payload);
            // This real owner repository returns only after inbox/Turn/Run/wake commit.
            $receipt = $this->intake->accept($trusted, $binding->snapshot);
            $receipt->replay($source, $source->payloadHash($binding->payload, $this->hasher), $this->hasher);

            return new InboxAcceptance($input->key(), $input->hash(), $receipt->sourceKey->value, $receipt->turnId->value);
        } catch (ContractViolation $failure) {
            throw new BridgeFailure($failure->errorCode === ErrorCode::Cancelled ? 'SOURCE_SUPERSEDED' : 'OWNER_INBOX_UNAVAILABLE');
        } catch (IntegrityConflict) {
            throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
        } catch (BridgeFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            // Commit may have happened. Retry the identical source; never retain owner diagnostics.
            throw new BridgeFailure('OWNER_INBOX_UNAVAILABLE');
        }
    }

    private function validatedBinding(IncomingInput $input): IntakeContext
    {
        $binding = ($this->prepare)($input);
        $tenant = $binding->execution->identity->tenant;

        // No implicit global tenant or assistant/session remapping on replay.
        if ($input->tenant === null || ! ($this->tenants?->matches($input->tenant, $binding->execution)
            ?? $input->tenant === $tenant->value)
            || $binding->instance->tenant->value !== $tenant->value
            || $binding->instance->value !== $input->target->assistant
            || $binding->execution->identity->policyRevision !== $input->target->policyRevision
            || $binding->payload->contentHash->value !== 'sha-256:'.$input->hash()) {
            throw new BridgeFailure('OWNER_INPUT_BINDING_INVALID');
        }

        return $binding;
    }
}
