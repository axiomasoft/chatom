<?php

declare(strict_types=1);

arch('strict types everywhere')
    ->expect('Chatom')
    ->toUseStrictTypes();

arch('no debugging leftovers')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'die'])
    ->not->toBeUsed();
