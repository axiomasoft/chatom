<?php

declare(strict_types=1);

$app = $argv[1] ?? '';

if ($app === '' || ! is_dir($app)) {
    fwrite(STDERR, "usage: patch-laravel-comments-consumer.php <app-dir>\n");
    exit(1);
}

$providers = $app.'/bootstrap/providers.php';

if (! is_file($providers)) {
    fwrite(STDERR, "missing bootstrap/providers.php\n");
    exit(1);
}

$contents = (string) file_get_contents($providers);

if (! str_contains($contents, 'CommentsServiceProvider')) {
    if (preg_match('/App\\\\Providers\\\\AppServiceProvider::class,?\n/', $contents) === 1) {
        $contents = (string) preg_replace(
            '/App\\\\Providers\\\\AppServiceProvider::class,?\n/',
            "App\\Providers\\AppServiceProvider::class,\n    App\\Providers\\CommentsServiceProvider::class,\n",
            $contents,
            1,
        );
    } else {
        $contents = (string) preg_replace('/];\s*$/', "    App\\Providers\\CommentsServiceProvider::class,\n];\n", $contents);
    }
    file_put_contents($providers, $contents);
}

$web = $app.'/routes/web.php';

if (is_file($web)) {
    file_put_contents($web, <<<'PHP'
<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome');

PHP);
}

$env = $app.'/.env';
$lines = [
    'DB_CONNECTION=sqlite',
    'DB_DATABASE='.$app.'/database/database.sqlite',
    'QUEUE_CONNECTION=sync',
    'CACHE_STORE=array',
    'CACHE_DRIVER=array',
    'SESSION_DRIVER=file',
    'BROADCAST_CONNECTION=log',
    'CHATOM_ID_STRATEGY=uuid7',
    'CHATOM_ACTOR_PROVIDER=App\\Chatom\\HeaderActorProvider',
    'CHATOM_USER_MODEL=App\\Models\\User',
];
$current = is_file($env) ? (string) file_get_contents($env) : '';
foreach ($lines as $line) {
    $key = strtok($line, '=');

    if (! is_string($key) || $key === '') {
        continue;
    }

    if (preg_match('/^'.preg_quote($key, '/').'=.*$/m', $current) === 1) {
        $current = (string) preg_replace('/^'.preg_quote($key, '/').'=.*$/m', $line, $current);
    } else {
        $current = rtrim($current, "\n")."\n".$line."\n";
    }
}
file_put_contents($env, $current);
