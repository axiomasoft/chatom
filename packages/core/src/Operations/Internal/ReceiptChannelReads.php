<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use LogicException;

/** Owner-only current-read frame for receipt resources that did not exist when Lock ran. */
final class ReceiptChannelReads
{
    /** @var list<OperationContext> */
    private static array $contexts = [];

    public static function run(OperationContext $context, Closure $work): mixed
    {
        self::$contexts[] = $context;

        try {
            return $work();
        } finally {
            array_pop(self::$contexts);
        }
    }

    public static function applies(SpaceId $space, ActorRef $actor): bool
    {
        $context = self::$contexts === [] ? null : self::$contexts[array_key_last(self::$contexts)];

        if ($context === null || $context->space()->value !== $space->value || ! $context->actor()->equals($actor)) {
            return false;
        }

        try {
            resolve(TransactionEpochs::class)->assertOperation($context, [Phase::Reauthorize]);

            return true;
        } catch (LogicException) {
            return false;
        }
    }
}
