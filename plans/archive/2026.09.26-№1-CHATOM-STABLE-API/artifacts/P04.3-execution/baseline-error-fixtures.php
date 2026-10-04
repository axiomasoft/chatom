<?php

declare(strict_types=1);

// Freeze NEW error fixtures through the previous committed renderer before applying the rename map.
require getcwd().'/vendor/autoload.php';
$baseline = $argv[1];
$destination = $argv[2];
$loader = new Composer\Autoload\ClassLoader;
foreach (glob($baseline.'/packages/*/composer.json') as $file) {
    $package = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    foreach ($package['autoload']['psr-4'] ?? [] as $namespace => $paths) {
        $loader->addPsr4($namespace, array_map(static fn (string $path): string => dirname($file).'/'.$path, (array) $paths));
    }
}
$loader->register(prepend: true);
$renderer = new ReflectionMethod(Chatom\ChatomServiceProvider::class, 'renderChatomException');
$failures = [
    'too_large' => new Chatom\Attachments\Exceptions\AttachmentTooLargeException(maxBytes: 1, actualBytes: 2),
    'disabled' => new Chatom\Attachments\Exceptions\AttachmentsDisabledException('Attachments are disabled for this space.'),
];
foreach ($failures as $name => $exception) {
    $file = $destination.'/chatom.channels.attachments.'.$name.'.json';
    if (file_exists($file)) {
        throw new RuntimeException('Existing golden must never be overwritten: '.$file);
    }
    $response = $renderer->invoke(null, $exception);
    $payload = ['body' => $response->getData(assoc: true), 'status' => $response->getStatusCode()];
    file_put_contents($file, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
    echo basename($file).' '.$payload['body']['error'].' '.$payload['status']."\n";
}
