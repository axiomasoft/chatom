<?php

declare(strict_types=1);

namespace Chatom\Pins\Models;

use Chatom\Attributes\Spi;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Config;
use Chatom\Messages\Models\Message;
use Chatom\Support\Models\Concerns\HasChatomKey;
use Chatom\Support\Models\Concerns\ResolvesConfiguredModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A pin within a channel.
 *
 * @property Carbon $pinned_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
abstract class Pin extends Model
{
    use HasChatomKey;
    use ResolvesConfiguredModel;

    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $guarded = [];

    /**
     * Base entity key for per-space subclasses (D13). Unused on the default
     * space, where getTable() resolves through Support\Config.
     */
    protected string $chatomEntity = 'pins';

    protected static function configuredModelClass(): string
    {
        $class = Config::model('pin');
        assert(is_a($class, self::class, true));

        return $class;
    }

    public function getTable(): string
    {
        return $this->table ?? Config::table('pins');
    }

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        /** @var class-string<Channel> $related */
        $related = Config::model('channel');

        return $this->belongsTo(related: $related, foreignKey: 'channel_id');
    }

    /**
     * @return BelongsTo<Message, $this>
     */
    public function message(): BelongsTo
    {
        /** @var class-string<Message> $related */
        $related = Config::model('message');

        return $this->belongsTo(related: $related, foreignKey: 'message_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pinned_at' => 'datetime',
        ];
    }
}
