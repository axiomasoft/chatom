<?php

declare(strict_types=1);

use AgenTools\Chatom\Data\IncomingInput;
use Chatom\Tests\Fixtures\AgenToolsChatom\PlatformIntakeFixture;

require $argv[1]; // Explicit source bootstrap, also used by the parent; never a host .env.
require_once __DIR__.'/ContractDoubles.php';
require_once __DIR__.'/PlatformIntakeFixture.php';

$fixture = new PlatformIntakeFixture(PlatformIntakeFixture::connect(), $argv[2]);
$input = IncomingInput::fromArray(json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR));
$pid = $fixture->pdo->query('select pg_backend_pid()')->fetchColumn();
echo json_encode(['ready' => true, 'pid' => $pid], JSON_THROW_ON_ERROR)."\n";
flush();

if (trim((string) fgets(STDIN)) !== 'go') {
    exit(2);
}
$receipt = $fixture->inbox()->accept($input);

if (($argv[4] ?? '') === 'crash') {
    exit(73); // Real owner commit, then process death before Chatom receives an ACK.
}
echo json_encode(get_object_vars($receipt), JSON_THROW_ON_ERROR)."\n";
