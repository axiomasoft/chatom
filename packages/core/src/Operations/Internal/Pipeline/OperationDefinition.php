<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptPolicy;
use Chatom\Operations\Pipeline\StageDefinition;

/**
 * A core operation and its mandatory stages. Within one phase the listed order is the fixed core chain;
 * contributed stages are placed around it but can never remove or reorder it. A terminal core stage must be
 * the last core stage of its phase.
 */
final readonly class OperationDefinition
{
    /**
     * @param  list<StageDefinition>  $stages  core stages ("core.*"), in chain order per phase
     * @param  class-string<ReceiptPolicy>|null  $receipts  idempotency policy when the command may carry a client key
     * @param  list<string>  $terminal  core stages that close their phase: every contributed stage of that phase runs
     *                                  before them (e.g. core.rate-limit, which charges the sender only for a send
     *                                  that passed every other check)
     */
    public function __construct(
        public string $id,
        public array $stages,
        public ?string $receipts = null,
        public array $terminal = [],
    ) {}
}
