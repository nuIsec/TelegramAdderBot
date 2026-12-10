<?php

declare(strict_types=1);

/**
 * CLI database migration script:
 *   php migrate.php
 *
 * Ensures all core tables exist and runs any pending SQL files in database/migrations/.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$baseDir = __DIR__;

spl_autoload_register(static function (string $class) use ($baseDir): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = $baseDir . DIRECTORY_SEPARATOR . 'bot' . DIRECTORY_SEPARATOR
        . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

App\Config\EnvLoader::load($baseDir . DIRECTORY_SEPARATOR . '.env');

$config = App\Config\Config::fromEnv($baseDir);
$connection = new App\Database\Connection($config);
$migrator = new App\Database\Migrator($connection, $baseDir);
$applied = $migrator->migrate();

fwrite(STDOUT, "MySQL target: {$config->dbHost}:{$config->dbPort}/{$config->dbDatabase}\n");
fwrite(STDOUT, "Core schema verified.\n");
if ($applied === []) {
    fwrite(STDOUT, "No pending custom migrations in database/migrations/.\n");
} else {
    foreach ($applied as $name) {
        fwrite(STDOUT, "Applied migration: {$name}\n");
    }
}
