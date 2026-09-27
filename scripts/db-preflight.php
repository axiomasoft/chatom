<?php

declare(strict_types=1);

try {
    $drivers = PDO::getAvailableDrivers();
    foreach (['sqlite', 'pgsql', 'mysql'] as $required) {
        if (! in_array($required, $drivers, true)) {
            throw new RuntimeException("Missing PDO driver: {$required}");
        }
    }
    $config = [];
    foreach (['CONNECTION', 'HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD'] as $key) {
        $value = getenv('DB_'.$key);

        if ($value === false || $value === '') {
            throw new RuntimeException("Missing DB_{$key}");
        }
        $config[$key] = $value;
    }

    if (! in_array($config['CONNECTION'], ['pgsql', 'mysql'], true)
        || ! in_array($config['HOST'], ['postgres', 'mysql', '127.0.0.1', 'localhost'], true)
        || ! ctype_digit($config['PORT'])
        || ! preg_match('/\A[a-z][a-z0-9_]*_test\z/', $config['DATABASE'])
        || ! preg_match('/\A[a-z][a-z0-9_]*\z/', $config['USERNAME'])) {
        throw new RuntimeException('Unsafe configured test identity');
    }
    $dsn = $config['CONNECTION'].':host='.$config['HOST'].';port='.$config['PORT'].';dbname='.$config['DATABASE'];
    $pdo = new PDO($dsn, $config['USERNAME'], $config['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    if ((int) $pdo->query('SELECT 1')->fetchColumn() !== 1) {
        throw new RuntimeException('SELECT 1 failed');
    }
    $actual = $pdo->query($config['CONNECTION'] === 'pgsql' ? 'SELECT current_database()' : 'SELECT database()')->fetchColumn();

    if ($actual !== $config['DATABASE'] || ! str_ends_with($actual, '_test')) {
        throw new RuntimeException('Actual test identity differs');
    }
    echo json_encode(['php' => PHP_VERSION, 'drivers' => $drivers, 'driver' => $config['CONNECTION'], 'host' => $config['HOST'], 'port' => $config['PORT'], 'configured_database' => $config['DATABASE'], 'actual_database' => $actual, 'configured_user' => $config['USERNAME'], 'select1' => true], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'DB preflight refused: '.$error->getMessage().PHP_EOL);
    exit(1);
}
