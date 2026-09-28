<?php

declare(strict_types=1);

arch('contracts are interfaces')
    ->expect('Chatom\Contracts')
    ->toBeInterfaces();

arch('domain exceptions extend the base ChatomException')
    ->expect('Chatom\Exceptions')
    ->toExtend('Chatom\Errors\Exceptions\ChatomException');

arch('enums live in the Enums namespace')
    ->expect('Chatom\Enums')
    ->toBeEnums();
