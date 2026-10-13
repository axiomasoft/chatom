<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;

pest()->group('database-free');

it('round trips the complete compiled application graph without dropping state', function (): void {
    $definitions = app(RuntimeDefinitions::class);
    $codec = new DefinitionsCodec;
    $copy = $codec->decode($codec->encode($definitions));

    expect($copy)->toEqual($definitions)
        ->and($copy->spaces->default()->isFrozen())->toBeTrue()
        ->and($copy->spaces->default()->hasOwnTables())->toBeFalse();
});
