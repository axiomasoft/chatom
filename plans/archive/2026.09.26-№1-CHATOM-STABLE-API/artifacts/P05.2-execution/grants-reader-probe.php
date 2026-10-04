<?php

declare(strict_types=1);

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Configuration\Internal\Services\CompileJournal;
use Chatom\Configuration\Internal\Services\JournalingConfigReader;

require dirname(__DIR__, 4).'/vendor/autoload.php';

$input = ['member' => ['send_message']];
$journal = new CompileJournal;
$reader = new JournalingConfigReader(
    'chatom.channel_types.custom',
    ['grants' => $input],
    $journal,
    new CompileContext('testing', 'sqlite', ['sqlite'], null, false),
);
$result = $reader->each(
    'grants',
    static fn (ConfigReader $grant, string $role): array => $grant->stringList($role, [], ['send_message']),
);

echo json_encode([
    'input' => $input,
    'output' => $result,
    'problems' => $journal->problems(),
    'schema' => $journal->schema(),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;

// A successful implementation must preserve the valid grant, not silently erase it.
exit($result === $input ? 0 : 1);
