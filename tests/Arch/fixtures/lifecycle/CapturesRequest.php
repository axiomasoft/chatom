<?php

declare(strict_types=1);

namespace Chatom\Tests\Lifecycle;

use Illuminate\Http\Request;

final class CapturesRequest
{
    public function __construct(public Request $request) {}
}
