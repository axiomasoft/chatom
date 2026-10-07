<?php
declare(strict_types=1);
require dirname(__DIR__, 4).'/vendor/autoload.php';
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Bench\Dataset\SeedManifest;
$pairs = ['enum_string' => [MessageStatus::Hidden, 'hidden'], 'null_array' => [null, []], 'array_order' => [['a'=>1,'b'=>2], ['b'=>2,'a'=>1]], 'reaction_order' => [['😀'=>2,'👍'=>3], ['👍'=>3,'😀'=>2]]];
foreach ($pairs as $name => [$a, $b]) {
    $legacy = $a != $b;
    $candidate = ($a <=> $b) !== 0;
    if ($legacy !== $candidate) { throw new RuntimeException($name.' differs'); }
    echo $name.' legacy='.json_encode($legacy).' candidate='.json_encode($candidate).' spaceship='.($a <=> $b).' no exception'.PHP_EOL;
}
$directory = sys_get_temp_dir().'/chatom-review-probe-'.bin2hex(random_bytes(6));
foreach ([0.0, 1.0, 1.25] as $seconds) {
    $manifest = new SeedManifest('tiny', 1, [], [], $seconds);
    $file = $manifest->write($directory);
    $decoded = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $read = SeedManifest::read($file);
    if ($read->seconds !== $seconds) { throw new RuntimeException('seconds mismatch'); }
    echo 'SeedManifest seconds='.json_encode($seconds).' json_type='.get_debug_type($decoded['seconds']).' read_type='.get_debug_type($read->seconds).' value='.$read->seconds.' no exception'.PHP_EOL;
}
echo 'All three reviewer findings disproved by PHP '.PHP_VERSION.'; source unchanged.'.PHP_EOL;
