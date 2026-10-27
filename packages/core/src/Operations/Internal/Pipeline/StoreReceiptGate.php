<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Exceptions\ReceiptContentionException;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptStrategy;
use Chatom\Operations\Internal\ReceiptChannelReads;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Closure;

/**
 * One receipt implementation for every idempotent operation. Runs inside the space transaction, after Lock.
 */
final readonly class StoreReceiptGate implements ReceiptGate
{
    public function __construct(
        private IdempotencyReceiptStore $store,
        private SpaceDefinitions $spaces,
        /** @var Closure(Closure(): mixed): mixed runs a replay in a decision frame: every seat read is locked and current (SenderAuthorization::deciding) */
        private Closure $currentReads,
    ) {}

    public function execute(ReceiptStrategy $policy, OperationContext $context, Closure $work): ReceiptOutcome
    {
        $intent = $policy->intent($context);

        if (! $intent instanceof ReceiptIntent) {
            $work();
            $context->put(new ReceiptVerdict($context->changed() ? ReceiptCode::Created : ReceiptCode::Unchanged, ranNow: true));

            return ReceiptOutcome::ran();
        }

        $ran = false;
        $result = $this->store->execute(
            space: $this->spaces->get($context->space()),
            intent: $intent,
            work: static function () use ($work, $policy, $context, &$ran): ReceiptCompletion {
                $work();
                $ran = true;

                return $policy->completion($context);
            },
        );

        if ($result->code === ReceiptCode::RolledBack) {
            return ReceiptOutcome::failed($result->cause ?? ReceiptIntentException::forMessage(match ($context->operation()) {
                'message.send' => 'Rolled-back send receipt has no cause.',
                'node.act' => 'Rolled-back extension receipt has no cause.',
                default => "Rolled-back receipt of [{$context->operation()}] has no cause.",
            }));
        }

        if ($result->code->conflicts()) {
            throw ReceiptConflictException::fromCode($result->code);
        }

        if ($result->code === ReceiptCode::InFlight) {
            throw new ReceiptContentionException(sqlstate: '40001', message: match ($context->operation()) {
                'message.send' => 'Send receipt is still in flight.',
                'node.act' => 'Extension receipt is still in flight.',
                default => "Receipt of [{$context->operation()}] is still in flight.",
            });
        }

        if ($ran) {
            $context->put(new ReceiptVerdict($result->code, ranNow: true));

            return ReceiptOutcome::ran();
        }

        // Replayed, or the unchanged outcome of an earlier run: the work did not run now. The replay admits the caller
        // against the seat as committed now, like Reauthorize.
        resolve(ReceiptChannelReads::class)->run($context, fn () => ($this->currentReads)(static fn () => $policy->replay($context, $result)));
        $context->put(new ReceiptVerdict($result->code, ranNow: false));

        return ReceiptOutcome::replayed();
    }
}
