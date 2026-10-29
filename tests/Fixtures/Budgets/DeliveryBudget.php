<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Budgets;

final class DeliveryBudget
{
    public static function violations(array $sample, array $registry): array
    {
        $errors = [];
        foreach (array_diff_key($registry['families'], $sample['families']) as $family => $_) {
            $errors[] = $family.': missing measurement';
        }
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

    /** Attribute unscoped ledger reads to every disabled family so constant SQL cannot hide behind N comparisons. */
    public static function families(array $queries, array $registry, array $enabled): array
    {
        $measurements = [];
        foreach ($registry['families'] as $family => $_) {
            $sql = 0;
            foreach ($queries as $query) {
                $webhook = str_contains($query['query'], 'webhook_deliveries');
                $core = str_contains($query['query'], 'outbox_deliveries');

                if ($family === 'baseline_send') {
                    $sql += (int) ($webhook || $core);
                } elseif ($family === 'webhooks') {
                    $sql += (int) $webhook;
                } elseif ($core) {
                    $keys = array_filter($query['bindings'], static fn ($binding): bool => is_string($binding) && preg_match('/^core\.(broadcast|push|agent|audit|search)(\.|$)/', $binding) === 1);
                    $sql += (int) ($keys === [] || array_filter($keys, static fn ($key): bool => $key === 'core.'.$family || str_starts_with($key, 'core.'.$family.'.')) !== []);
                }
            }
            $measurements[$family] = ['enabled' => in_array($family, $enabled, true), 'sql' => $sql];
        }

        return $measurements;
    }
}
