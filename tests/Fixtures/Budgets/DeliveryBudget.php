<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Budgets;

final class DeliveryBudget
{
    public static function violations(array $sample, array $registry): array
    {
        $errors = [];
        foreach ($sample['families'] as $family => $measurement) {
            if (! $measurement['enabled'] && $measurement['sql'] !== $registry['families'][$family]['disabled_delivery_sql']) {
                $errors[] = $family.': disabled destination SQL';
            }
        }
        if ($sample['broadcast_rows'] > $sample['destinations'] || $sample['broadcast_commands'] > $registry['families']['broadcast']['bulk_delivery_commands_max']) {
            $errors[] = 'broadcast: destination bound';
        }
        foreach (['parent_intent_writes', 'transaction_roster_reads', 'transaction_presence_reads'] as $axis) {
            if ($sample['push'][$axis] !== $registry['families']['push'][$axis]) {
                $errors[] = 'push: '.$axis;
            }
        }
        if ($sample['worker_children'] > $registry['push']['fanout_after_claim']['staged_children_max']) {
            $errors[] = 'push: worker page';
        }
        if ($sample['synchronous_recipient_calls'] !== 0) {
            $errors[] = 'send: synchronous recipient work';
        }
        return $errors;
    }
}
