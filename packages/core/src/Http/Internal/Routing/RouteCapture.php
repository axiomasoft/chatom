<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Routing;

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;

/** Keep every add, including routes Laravel's method/domain/URI index overwrites. */
final class RouteCapture extends RouteCollection
{
    /** @var list<Route> */
    public array $declarations = [];

    public function add(Route $route): Route
    {
        $this->declarations[] = $route;

        return parent::add($route);
    }
}
