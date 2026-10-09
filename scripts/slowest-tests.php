<?php

declare(strict_types=1);

// Prints the slowest test files of a JUnit log: slowest-tests.php <junit.xml> [count]
$file = $argv[1] ?? '';
$count = (int) ($argv[2] ?? 10);

if (! is_file($file)) {
    fwrite(STDERR, "usage: slowest-tests.php <junit.xml> [count]\n");
    exit(2);
}
$xml = simplexml_load_file($file);

if ($xml === false) {
    fwrite(STDERR, "unreadable JUnit log: {$file}\n");
    exit(2);
}
$seconds = [];
foreach ($xml->xpath('//testcase') ?: [] as $case) {
    $path = (string) ($case['file'] ?? $case['classname']);
    $seconds[$path] = ($seconds[$path] ?? 0.0) + (float) $case['time'];
}
arsort($seconds);
printf("slowest test files (seconds, summed over their tests):\n");
foreach (array_slice($seconds, 0, $count, true) as $path => $time) {
    printf("%8.1f  %s\n", $time, $path);
}
