<?php

declare(strict_types=1);

namespace Chatom\Support\Internal\Models\Concerns;

use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Model;

/**
 * Casts the optional `extra_data` jsonb escape-hatch (D4) to a mutable
 * ArrayObject. AsArrayObject leaves a null column as null and only materialises
 * on access, so reads stay null-safe and nested writes persist.
 *
 * @mixin Model
 */
trait HasExtraData
{
    /**
     * Merge the extra_data cast into the model's cast map.
     */
    public function initializeHasExtraData(): void
    {
        $this->mergeCasts(['extra_data' => AsArrayObject::class]);
    }
}
