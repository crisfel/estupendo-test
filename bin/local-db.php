<?php

declare(strict_types=1);

$root = dirname(__DIR__);
chdir($root);

$command = $argv[1] ?? '';
$confirmation = $argv[2] ?? '';

if ($command !== 'local:db:migrate'
    || $confirmation !== '--confirm=conjunto-residencial-v1'
    || count($argv) !== 3) {
    fwrite(STDERR, "Uso: php bin/local-db.php local:db:migrate --confirm=conjunto-residencial-v1\n");
    exit(2);
}

if (!is_file($root . '/.env')) {
    fwrite(STDERR, "Falta .env. El wrapper local no puede ejecutarse sin la configuración de la aplicación.\n");
    exit(1);
}

putenv('APP_ENV=local');
$_ENV['APP_ENV'] = 'local';
$_SERVER['APP_ENV'] = 'local';

require $root . '/vendor/autoload.php';
require $root . '/seguridad/mecanismos/bootstrap.php';

try {
    $app = require $root . '/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();

    $status = $kernel->call($command, ['--confirm' => 'conjunto-residencial-v1']);
    $output = $kernel->output();

    if ($output !== '') {
        fwrite(STDOUT, $output);
    }

    exit((int) $status);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
