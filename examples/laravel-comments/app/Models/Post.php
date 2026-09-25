<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * External host entity for the comments panel. chatom does not own this table.
 */
final class Post extends Model
{
    protected $guarded = [];
}
