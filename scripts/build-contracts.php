<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$providers = [];
$directories = [];
foreach (glob($root.'/packages/*/composer.json') ?: [] as $file) {
    $manifest = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $directories[$manifest['name']] = dirname($file);
    $providers = [...$providers, ...($manifest['extra']['laravel']['providers'] ?? [])];
}
$providers = array_values(array_unique($providers));
sort($providers);
$app = Application::create(options: ['extra' => [
    'providers' => $providers,
    'env' => ['APP_ENV=testing', 'DB_CONNECTION=sqlite', 'DB_DATABASE=:memory:'],
    'dont-discover' => ['*'],
]]);
$app->make(Kernel::class)->bootstrap();
$families = $app->make(EventFamilyRegistry::class)->all();
usort($families, static fn ($left, $right): int => strcmp($left->type(), $right->type()));

if (in_array('--families', $argv, true)) {
    echo json_encode(array_map(static fn (EventFamily $family): array => $family->toArray(), $families), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    exit(0);
}
// Preserve empty JSON objects (e.g. an open request properties map) through the merge.
$decode = static function (string $file): array {
    $convert = function (mixed $value) use (&$convert): mixed {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);

            return $properties === [] ? $value : array_map($convert, $properties);
        }

        return is_array($value) ? array_map($convert, $value) : $value;
    };

    return $convert(json_decode((string) file_get_contents($file), false, flags: JSON_THROW_ON_ERROR));
};
$owners = ['core' => 'axiomasoft/chatom', ...$app->make(RuntimeDefinitions::class)->plugins->packages];
ksort($owners);

$document = [
    'openapi' => '3.1.1',
    'jsonSchemaDialect' => 'https://spec.openapis.org/oas/3.1/dialect/base',
    'info' => ['title' => 'Chatom HTTP', 'version' => '1.0.0-rc.1'],
    'paths' => [],
    'components' => [],
];
$operations = [];
$pathOwners = [];
$schemaOwners = [];
$references = [];

$rewrite = function (mixed $value, string $owner, string $directory) use (&$rewrite, &$references, $decode): mixed {
    if (! is_array($value)) {
        return $value;
    }

    if (isset($value['$ref'])) {
        $ref = $value['$ref'];

        if (str_starts_with($ref, '#/components/')) {
            $parts = explode('/', $ref, 4);
            $value['$ref'] = '#/components/'.$parts[2].'/'.$owner.'__'.$parts[3];
        } elseif (! str_starts_with($ref, '#') && ! str_starts_with($ref, 'urn:')) {
            [$path, $fragment] = array_pad(explode('#', $ref, 2), 2, null);
            $file = realpath($directory.'/'.$path);

            if ($file === false || ! str_starts_with($file, realpath(preg_replace('~/resources/contracts(?:/.*)?$~', '/resources/contracts', $directory)).DIRECTORY_SEPARATOR)) {
                throw new RuntimeException("{$owner}: invalid external schema reference {$ref}");
            }
            $schema = $decode($file);
            $value['$ref'] = ($schema['$id'] ?? throw new RuntimeException("{$owner}: schema {$file} has no id")).($fragment === null ? '' : '#'.$fragment);
        }

        if (str_starts_with($value['$ref'], 'urn:')) {
            $references[] = [$owner, explode('#', $value['$ref'], 2)[0]];
        }
    }
    foreach ($value as $key => $child) {
        $value[$key] = $rewrite($child, $owner, $directory);
    }

    return $value;
};

foreach ($owners as $owner => $package) {
    $packageRoot = $directories[$package] ?? InstalledVersions::getInstallPath($package) ?? throw new RuntimeException('Missing contract package: '.$package);
    $directory = $packageRoot.'/resources/contracts';

    if (is_dir($directory.'/json-schema')) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory.'/json-schema', FilesystemIterator::SKIP_DOTS));
        $schemas = [];
        foreach ($files as $file) {
            if ($file->getExtension() === 'json') {
                $schemas[] = $file->getPathname();
            }
        }
        sort($schemas);
        foreach ($schemas as $file) {
            $schema = $decode($file);
            $id = $schema['$id'] ?? throw new RuntimeException("{$owner}: missing schema id in {$file}");

            if (isset($schemaOwners[$id])) {
                throw new RuntimeException("Schema {$id}: conflict between {$schemaOwners[$id]} and {$owner}");
            }
            $schemaOwners[$id] = $owner;
            $name = $owner.'__'.str_replace('/', '__', substr($file, strlen($directory.'/json-schema/'), -5));
            $document['components']['schemas'][$name] = $rewrite($schema, $owner, dirname($file));
        }
    }

    if (! is_file($directory.'/openapi.json')) {
        continue;
    }
    $source = $decode($directory.'/openapi.json');
    $document['servers'] ??= $source['servers'] ?? [];
    foreach ($source['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            $identity = $path.' '.$method;

            if (isset($pathOwners[$identity])) {
                throw new RuntimeException("Path {$identity}: conflict between {$pathOwners[$identity]} and {$owner}");
            }
            $pathOwners[$identity] = $owner;

            if (is_array($operation) && isset($operation['operationId'])) {
                $id = $operation['operationId'];

                if (isset($operations[$id])) {
                    throw new RuntimeException("operationId {$id}: conflict between {$operations[$id]} and {$owner}");
                }
                $operations[$id] = $owner;
            }
            $document['paths'][$path][$method] = $rewrite($operation, $owner, $directory);
        }
    }
    foreach ($source['components'] ?? [] as $group => $entries) {
        foreach ($entries as $name => $value) {
            $key = $owner.'__'.$name;

            if (isset($document['components'][$group][$key])) {
                throw new RuntimeException("Component {$key}: conflict within {$owner}");
            }
            $document['components'][$group][$key] = $rewrite($value, $owner, $directory);
        }
    }
}
foreach ($references as [$owner, $id]) {
    if (! isset($schemaOwners[$id])) {
        throw new RuntimeException("{$owner}: unresolved schema {$id}");
    }

    if ($owner === 'core' && $schemaOwners[$id] !== 'core') {
        throw new RuntimeException("Core references foreign schema {$id} owned by {$schemaOwners[$id]}");
    }
}
// Sort objects recursively while preserving arrays, including enum and required order.
$sort = function (array $value) use (&$sort): array {
    if (! array_is_list($value)) {
        ksort($value);
    }
    foreach ($value as $key => $child) {
        if (is_array($child)) {
            $value[$key] = $sort($child);
        }
    }

    return $value;
};
$asyncapi = [
    'asyncapi' => '3.0.0',
    'info' => ['title' => 'Chatom realtime and webhooks', 'version' => '1.0.0-rc.1'],
    'defaultContentType' => 'application/cloudevents+json',
    'channels' => [],
    'operations' => [],
    'components' => ['messages' => [], 'schemas' => []],
];
$schemasById = [];
foreach ($document['components']['schemas'] as $schema) {
    $schemasById[$schema['$id']] = $schema;
}
// AsyncAPI's JSON Schema payloads are self-contained: no network URN resolution.
$embed = function (mixed $schema, array &$definitions) use (&$embed, &$schemasById): mixed {
    if (! is_array($schema)) {
        return $schema;
    }

    if (isset($schema['$ref']) && str_starts_with($schema['$ref'], 'urn:')) {
        $id = $schema['$ref'];

        $name = str_replace([':', '/', '.'], '_', $id);

        if (! array_key_exists($name, $definitions)) {
            $definitions[$name] = [];
            $definitions[$name] = $embed($schemasById[$id] ?? throw new RuntimeException('Unknown AsyncAPI schema: '.$id), $definitions);
        }

        return ['$ref' => '#/components/schemas/'.$name];
    }
    unset($schema['$schema'], $schema['$id']);
    foreach ($schema as $key => $value) {
        $schema[$key] = $embed($value, $definitions);
    }

    return $schema;
};
$channels = [
    'shared' => ['address' => 'chatom.channel.{channelId}', 'parameter' => 'channelId'],
    'viewer' => ['address' => 'chatom.user.{userId}', 'parameter' => 'userId'],
    'presence' => ['address' => 'chatom.channel.{channelId}', 'parameter' => 'channelId'],
    'webhook' => ['address' => null, 'parameter' => null],
];
foreach ($channels as $name => $channel) {
    $asyncapi['channels'][$name] = [
        'address' => $channel['address'],
        'description' => $name === 'webhook' ? 'Host-configured webhook endpoint.' : 'Echo '.$name.' channel.',
        'messages' => [],
    ];

    if ($channel['parameter'] !== null) {
        $asyncapi['channels'][$name]['parameters'][$channel['parameter']] = ['description' => 'Resource identifier.'];
    }
}
$envelope = $decode($directories['axiomasoft/chatom'].'/resources/contracts/events/envelope.json');
foreach ($families as $family) {
    $data = $decode($directories[$owners[$family->owner]].'/resources/contracts/events/'.$family->schema.'.json');
    $schemasById[$data['$id']] = $data;
}
foreach ($families as $family) {
    $packageRoot = $directories[$owners[$family->owner]];
    $data = $decode($packageRoot.'/resources/contracts/events/'.$family->schema.'.json');
    $schema = $envelope;
    $schema['properties']['type'] = ['const' => $family->type()];
    $schema['properties']['dataschema'] = ['const' => $family->dataschema()];
    $schema['properties']['data'] = $data;
    $key = str_replace('.', '_', $family->type());
    $definitions = [];
    $payload = $embed($schema, $definitions);

    if ($definitions !== []) {
        $asyncapi['components']['schemas'] = [...$asyncapi['components']['schemas'], ...$definitions];
    }
    $asyncapi['components']['messages'][$key] = [
        'name' => $family->type(),
        'contentType' => 'application/cloudevents+json',
        'payload' => ['schemaFormat' => 'application/schema+json;version=draft-07', 'schema' => $payload],
    ];
    $reference = ['$ref' => '#/components/messages/'.$key];
    $asyncapi['channels'][$family->audience->value]['messages'][$key] = $reference;

    if ($family->webhook) {
        $webhookKey = $key.'_webhook';
        $asyncapi['channels']['webhook']['messages'][$webhookKey] = ['$ref' => '#/components/messages/'.$webhookKey];
        $asyncapi['components']['messages'][$webhookKey] = $asyncapi['components']['messages'][$key];
        $asyncapi['components']['messages'][$webhookKey]['headers'] = [
            'type' => 'object',
            'required' => ['webhook-id', 'webhook-timestamp', 'webhook-signature'],
            'properties' => [
                'webhook-id' => ['type' => 'string'],
                'webhook-timestamp' => ['type' => 'string'],
                'webhook-signature' => ['type' => 'string'],
            ],
        ];
    }
}
foreach (array_keys($channels) as $name) {
    $asyncapi['operations']['receive'.ucfirst($name)] = [
        'action' => 'receive',
        'channel' => ['$ref' => '#/channels/'.$name],
    ];

    if ($name === 'webhook') {
        $asyncapi['operations']['receiveWebhook']['bindings']['http'] = [
            'method' => 'POST', 'bindingVersion' => '0.3.0',
        ];
    }
}
foreach (['openapi' => $document, 'asyncapi' => $asyncapi] as $name => $contract) {
    $content = json_encode($sort($contract), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    $target = $root.'/docs/reference/contracts/'.$name.'.json';

    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $content) {
            fwrite(STDERR, "contracts: stale docs/reference/contracts/{$name}.json\n");
            exit(1);
        }
    } else {
        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0755, true);
        }
        file_put_contents($target, $content);
    }
}
