<?php

declare(strict_types=1);

namespace Chatom\Operations\Models;

use Chatom\Configuration\Config;
use Illuminate\Database\Eloquent\Model;

/**
 * One durable receipt row on the panel connection (D19). Identity is the
 * composite `receipt_key`, not a surrogate id.
 *
 * @property string $panel_id
 * @property string $actor_namespace
 * @property string $actor_id
 * @property string $operation
 * @property string $target_key
 * @property string $client_key
 * @property int $fingerprint_version
 * @property string $fingerprint
 * @property string $state
 * @property string|null $outcome
 * @property string|null $resource_type
 * @property string|null $resource_id
 * @property string|null $delivery_intent_id
 * @property string $retention
 * @property int $attempt
 */
class OperationReceipt extends Model
{
    protected $guarded = [];

    public $incrementing = false;

    protected $primaryKey = 'client_key';

    protected $hidden = ['receipt_key_hash'];

    protected $keyType = 'string';

    protected string $chatomEntity = 'receipts';

    public function getTable(): string
    {
        return $this->table ?? Config::table('receipts');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fingerprint_version' => 'integer',
            'attempt' => 'integer',
        ];
    }
}
