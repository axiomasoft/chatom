<?php

declare(strict_types=1);

require getcwd().'/vendor/autoload.php';
if (isset($argv[1])) {
    $loader = new Composer\Autoload\ClassLoader;
    $loader->addPsr4('Chatom\\', $argv[1].'/packages/core/src');
    $loader->register(prepend: true);
}
$statuses = [];
foreach (Chatom\Errors\Enums\ErrorCode::cases() as $code) {
    $statuses[$code->value] = Chatom\Http\Internal\Contract\ErrorStatus::http(method_exists($code, 'category') ? $code->category() : $code);
}
ksort($statuses);
echo json_encode($statuses, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
