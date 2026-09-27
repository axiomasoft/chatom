<?php

declare(strict_types=1);

// Synthetic JUnit is a controlled comparator input, never execution evidence.
$root = dirname(__DIR__);
$catalog = json_decode(file_get_contents($root.'/tests/Support/db-known-red/mysql.json'), true, flags: JSON_THROW_ON_ERROR);
$scratch = sys_get_temp_dir().'/chatom-known-red-'.bin2hex(random_bytes(8));
mkdir($scratch);
$entries = $catalog['entries'];

if ($entries === []) {
    $entries = [['test' => 'Control::known', 'reason' => 'Synthetic comparator control', 'owner' => 'P07.6']];
}
$version = $entries[0]['versions'][0] ?? '8.4';
$entries = array_values(array_filter($entries, fn (array $entry): bool => ! isset($entry['versions']) || in_array($version, $entry['versions'], true)));
$catalog['entries'] = $entries;
$xml = new SimpleXMLElement('<testsuites><testsuite/></testsuites>');
foreach ($entries as $entry) {
    [$class, $name] = explode('::', $entry['test'], 2);
    $case = $xml->testsuite->addChild('testcase');
    $case->addAttribute('classname', $class);
    $case->addAttribute('name', $name);
    $case->addChild('failure', 'Controlled known failure');
}
$xml->asXML($scratch.'/junit.xml');
$invoke = function (array $fixture, string $name, bool $green) use ($root, $scratch, $version): void {
    file_put_contents($scratch.'/catalog.json', json_encode($fixture, JSON_THROW_ON_ERROR));
    $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/scripts/db-known-red.php')
        .' --junit='.escapeshellarg($scratch.'/junit.xml').' --catalog='.escapeshellarg($scratch.'/catalog.json').' --version='.escapeshellarg($version).' 2>&1';
    exec($command, $output, $exit);
    file_put_contents($root.'/var/gate-sensitivity/db-known-red-'.$name.'.log', implode("\n", $output)."\n");

    if (($exit === 0) !== $green) {
        throw new RuntimeException('GATE-DB-KNOWN-RED unexpected result: '.$name);
    }
};

try {
    $invoke($catalog, 'positive', true);
    $removed = $catalog;
    array_shift($removed['entries']);
    $invoke($removed, 'removed', false);
    $added = $catalog;
    $added['entries'][] = ['test' => 'Control::nonexistent', 'reason' => 'Synthetic comparator control', 'owner' => 'P07.6'];
    $invoke($added, 'nonexistent', false);
    $xml = new SimpleXMLElement('<testsuites><testsuite/></testsuites>');
    $xml->asXML($scratch.'/junit.xml');
    $invoke($catalog, 'empty', false);
    $case = $xml->testsuite->addChild('testcase');
    $case->addAttribute('classname', 'Control');
    $case->addAttribute('name', 'skipped');
    $case->addChild('skipped');
    $xml->asXML($scratch.'/junit.xml');
    $invoke($catalog, 'skipped-only', false);
    echo 'GATE-DB-KNOWN-RED rejects new failure, fixed entry, empty and skipped-only suites'.PHP_EOL;
} finally {
    foreach (glob($scratch.'/*') as $file) {
        unlink($file);
    }
    rmdir($scratch);
}
