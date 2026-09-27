<?php
declare(strict_types=1);
require __DIR__.'/../pp/vendor/autoload.php';
spl_autoload_register(function (string $c): void {
    foreach (['Chatom\\Tests\\Fixtures\\Api\\Forum\\' => __DIR__.'/fx/packages/forum/src/', 'Chatom\\Tests\\Fixtures\\Api\\' => __DIR__.'/fx/packages/core/src/', 'Chatom\\Tests\\' => __DIR__.'/tests/', 'Chatom\\' => __DIR__.'/packages/core/src/'] as $p => $d) {
        if (str_starts_with($c, $p)) { $f = $d.str_replace('\\', '/', substr($c, strlen($p))).'.php'; if (is_file($f)) { require $f; } return; }
    }
});
$root = __DIR__.'/fx';
$s = new Chatom\Tests\Arch\Support\ApiSurface($root, ['core' => $root.'/packages/core/src', 'forum' => $root.'/packages/forum/src'], 'Chatom\\Tests\\Fixtures\\Api\\');
echo implode("\n", $s->violations()), "\n";
