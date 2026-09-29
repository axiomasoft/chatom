<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Controllers;

use Chatom\Http\Concerns\ResolvesChatomHttp;
use Illuminate\Routing\Controller as BaseController;

abstract class Controller extends BaseController
{
    use ResolvesChatomHttp;
}
