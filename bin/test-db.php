<?php

declare(strict_types=1);

$root = dirname(__DIR__);
chdir($root);

$allowed = [
    'test:db:check',
    'test:db:verify',
    'test:db:migrate',
    'test:db:seed',
    'test:db:test',
];

$command = $argv[1] ?? '';

if (!in_array($command, $allowed, true) || count($argv) !== 2) {
    fwrite(STDERR, "Uso: php bin/test-db.php <test:db:check|test:db:verify|test:db:migrate|test:db:seed|test:db:test>\n");
    exit(2);
}

if (!is_file($root . '/.env.TEST')) {
    fwrite(STDERR, "Falta .env.TEST. El lanzador no puede ejecutarse sin el entorno TEST.\n");
    exit(1);
}

require $root . '/vendor/autoload.php';

// El contenedor app define DB_HOST=mysql/DB_DATABASE=invoices. Se limpian
// las claves que debe controlar .env.TEST para que createImmutable no las
// conserve y el wrapper use mysql-test/estupendo-test.
foreach ([
    'APP_ENV',
    'APP_KEY',
    'APP_DEBUG',
    'APP_URL',
    'DB_CONNECTION',
    'DB_HOST',
    'DB_PORT',
    'DB_DATABASE',
    'DB_USERNAME',
    'DB_PASSWORD',
    'DB_URL',
    'CACHE_STORE',
    'SESSION_DRIVER',
    'QUEUE_CONNECTION',
    'MAIL_MAILER',
    'BROADCAST_CONNECTION',
    'FILESYSTEM_DISK',
] as $key) {
    unset($_ENV[$key], $_SERVER[$key]);
    putenv($key);
}

\Dotenv\Dotenv::createImmutable($root, '.env.TEST')->safeLoad();

putenv('APP_ENV=TEST');
$_ENV['APP_ENV'] = 'TEST';
$_SERVER['APP_ENV'] = 'TEST';

try {
    $app = require $root . '/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

    // handle() bootstrapea la aplicación y escribe directamente en la salida
    // real, por lo que el wrapper muestra el resultado y el exit code tal cual.
    $status = $kernel->handle(
        new Symfony\Component\Console\Input\ArrayInput([$command]),
        new Symfony\Component\Console\Output\ConsoleOutput(),
    );

    exit((int) $status);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
