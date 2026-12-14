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
use AgenToolsPlatform\Core\Common\IdentityKeys;
use AgenToolsPlatform\Core\Common\InputPayload;
use AgenToolsPlatform\Core\Common\IntegrityConflict;
use AgenToolsPlatform\Core\Common\PayloadHash;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SourceIdentity;
use AgenToolsPlatform\Core\Security\TrustedInput;
use AgenToolsPlatform\Postgres\Inbox\IntakeRepository;
use AgenToolsPlatform\Postgres\Inbox\SourceKey;
use AgenToolsPlatform\Postgres\Runtime\RepositoryContext;
use Closure;
use Throwable;

/** Optional PostgreSQL intake adapter; no default host mapping or dependency installation. */
final readonly class PostgresInbox implements IncomingInbox
{
    /**
     * @param  Closure(IncomingInput): IntakeContext  $prepare
     * @param  (Closure(IncomingInput): mixed)|null  $legacyLookup
     */
    public function __construct(
        private IntakeRepository $intake,
        private CanonicalHasher $hasher,
        private Closure $prepare,
        private ?TenantMapping $tenants = null,
        private ?RepositoryContext $environment = null,
        private ?Closure $legacyLookup = null,
        private bool $legacyWritersFenced = false,
    ) {}

    /**
     * Return a copy wired with explicit legacy v1 reconciliation and writer-fencing policy.
     *
     * @param  (Closure(IncomingInput): mixed)|null  $legacyLookup
     */
    public function withLegacyReconciliation(?Closure $legacyLookup = null, ?bool $legacyWritersFenced = null): self
    {
        $effectiveLookup = $legacyLookup ?? $this->legacyLookup;
        $effectiveFenced = $legacyWritersFenced ?? $this->legacyWritersFenced;

        if ($effectiveLookup === $this->legacyLookup && $effectiveFenced === $this->legacyWritersFenced) {
            return $this;
        }

        return new self(
            intake: $this->intake,
            hasher: $this->hasher,
            prepare: $this->prepare,
            tenants: $this->tenants,
            environment: $this->environment,
            legacyLookup: $effectiveLookup,
            legacyWritersFenced: $effectiveFenced,
        );
    }

    /**
     * Authoritatively reconcile or exclude a pre-deploy v1 base-format acceptance in PostgreSQL.
     *
     * Returns the recovered {@see InboxAcceptance} when a matching legacy row exists, `null` when
     * the owner store authoritatively confirms no legacy row exists, or throws a retryable
     * {@see BridgeFailure} when reconciliation capability or owner storage is unavailable.
     */
    public function findLegacyAcceptance(IncomingInput $input): ?InboxAcceptance
    {
        try {
            $binding = $this->validatedBinding($input);

            return $this->findLegacyAcceptanceWithBinding($input, $binding);
        } catch (ContractViolation $failure) {
            throw new BridgeFailure($failure->errorCode === ErrorCode::Cancelled ? 'SOURCE_SUPERSEDED' : 'OWNER_INBOX_UNAVAILABLE');
        } catch (IntegrityConflict) {
            throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
        } catch (BridgeFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new BridgeFailure('OWNER_INBOX_UNAVAILABLE');
        }
    }

    public function accept(IncomingInput $input): InboxAcceptance
    {
        try {
            $binding = $this->validatedBinding($input);

            if ($input->version === IncomingInput::VERSION_LEGACY) {
                $legacy = $this->findLegacyAcceptanceWithBinding($input, $binding);
                if ($legacy instanceof InboxAcceptance) {
                    if ($legacy->key !== $input->legacyKey()
                        || $legacy->receiptRef === ''
                        || $legacy->turnRef === '') {
                        throw new BridgeFailure('OWNER_ACK_INVALID');
                    }

                    if (! hash_equals($input->legacyHash(), $legacy->hash)) {
                        throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
                    }

                    return $legacy;
                }

                // IntakeRepository enforces uniqueness on a single source_event_key; without an atomic
                // dual-key reservation across legacyKey and canonicalKey, admitting canonicalKey while
                // pre-P0.3 legacy workers may still commit legacyKey risks duplicate Turns.
                if (! $this->legacyWritersFenced) {
                    throw new BridgeFailure('LEGACY_WRITERS_NOT_FENCED');
                }
            }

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

    private function findLegacyAcceptanceWithBinding(IncomingInput $input, IntakeContext $binding): ?InboxAcceptance
    {
        if ($this->legacyLookup instanceof Closure) {
            try {
                /** @var mixed $found */
                $found = ($this->legacyLookup)($input);
            } catch (BridgeFailure $failure) {
                throw $failure;
            } catch (Throwable) {
                throw new BridgeFailure('LEGACY_RECEIPT_LOOKUP_UNAVAILABLE');
            }

            if ($found === null || $found instanceof InboxAcceptance) {
                return $found;
            }

            throw new BridgeFailure('LEGACY_RECEIPT_LOOKUP_UNAVAILABLE');
        }

        if (! $this->environment instanceof RepositoryContext) {
            throw new BridgeFailure('LEGACY_RECEIPT_RECONCILIATION_UNAVAILABLE');
        }

        $this->environment->authorize($binding->execution, $binding->snapshot);

        $legacySource = new SourceIdentity($binding->instance, 'chatom.initial.v1', $input->legacyKey());
        $expectedSourceKey = $legacySource->key($this->hasher)->value;
        $keys = new IdentityKeys($this->hasher);
        $expectedTurn = $keys->turn($legacySource);
        $expectedRun = $keys->run($expectedTurn);

        $db = $this->environment->db;
        $saved = $db->row(
            'SELECT t.id, t.session_id, t.payload_hash, t.input_ref, i.id AS source_key, r.id AS run_id'
            .' FROM '.$db->table('turns').' t'
            .' LEFT JOIN '.$db->table('inbox').' i'
            .' ON i.tenant_id=t.tenant_id AND i.turn_id=t.id AND i.source=t.source AND i.source_event_key=t.source_event_key'
            .' LEFT JOIN '.$db->table('runs').' r'
            .' ON r.tenant_id=t.tenant_id AND r.turn_id=t.id AND r.id=:run'
            .' WHERE t.tenant_id=:tenant AND t.source=:source AND t.source_event_key=:event',
            [
                'tenant' => $expectedTurn->tenant->value,
                'source' => $legacySource->kind,
                'event' => SourceKey::event($legacySource),
                'run' => $expectedRun->value,
            ],
        );

        if ($saved === null) {
            return null;
        }

        $savedInputRef = is_string($saved['input_ref'] ?? null) ? $saved['input_ref'] : null;
        if ($savedInputRef === null || $savedInputRef === '') {
            throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
        }

        $legacyPayload = new InputPayload(
            new Ref($binding->execution->identity->tenant, $savedInputRef),
            new PayloadHash('sha-256:'.$input->legacyHash()),
        );
        $expectedPayloadHash = substr($legacySource->payloadHash($legacyPayload, $this->hasher)->value, 8);

        if (($saved['id'] ?? null) !== $expectedTurn->value
            || ($saved['source_key'] ?? null) !== $expectedSourceKey
            || ($saved['session_id'] ?? null) !== $binding->execution->session->value
            || ($saved['run_id'] ?? null) !== $expectedRun->value
            || ! is_string($saved['payload_hash'] ?? null)
            || ! hash_equals($expectedPayloadHash, $saved['payload_hash'])) {
            throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
        }

        return new InboxAcceptance($input->legacyKey(), $input->legacyHash(), $expectedSourceKey, $expectedTurn->value);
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
