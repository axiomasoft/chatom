<?php

declare(strict_types=1);

// N12: a script reads the plan directory.
$plan = json_decode((string) file_get_contents(dirname(__DIR__).'/plans/2026.10.10-x/plan.json'), true);
