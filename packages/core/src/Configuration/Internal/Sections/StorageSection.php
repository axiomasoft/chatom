<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Channels\Internal\Models\DefaultChannel;
use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Members\Internal\Models\DefaultChannelMember;
use Chatom\Mentions\Internal\Models\DefaultMention;
use Chatom\Messages\Internal\Models\DefaultMessage;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Pins\Internal\Models\DefaultPin;
use Chatom\Reactions\Internal\Models\DefaultReaction;
use Illuminate\Database\Eloquent\Model;

final class StorageSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom';
    }

    public function settingsClass(): string
    {
        return StorageSettings::class;
    }

    public function compile(ConfigReader $config): StorageSettings
    {
        $tables = $config->stringMap('table_names', [
            'channels' => 'chatom_channels',
            'members' => 'chatom_members',
            'messages' => 'chatom_messages',
            'reactions' => 'chatom_reactions',
            'pins' => 'chatom_pins',
            'mentions' => 'chatom_mentions',
            'receipts' => 'chatom_receipts',
            'outbox' => 'chatom_outbox',
            'webhook_deliveries' => 'chatom_webhook_deliveries',
        ]);
        $models = $config->stringMap('models', ['channel' => DefaultChannel::class, 'member' => DefaultChannelMember::class, 'message' => DefaultMessage::class, 'reaction' => DefaultReaction::class, 'pin' => DefaultPin::class, 'mention' => DefaultMention::class, 'receipt' => IdempotencyReceipt::class, 'outbox' => OutboxMessage::class]);
        foreach ($tables as $key => $name) {
            if (strlen($name) > 63 || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) !== 1) {
                $config->fail("table_names.{$key}", "table_names.{$key} [{$name}] is not a valid SQL identifier (letters, digits, underscore; max 63).");
            }
        }
        foreach ($models as $key => $class) {
            if (! class_exists($class) || ! is_a($class, Model::class, true)) {
                $config->fail("models.{$key}", "models.{$key} names unknown or non-model class [{$class}].");
            }
        }

        return new StorageSettings($tables, $models);
    }
}
