<?php

use App\Services\TicketAccessService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';

// Impedir operaciones fuera del entorno de pruebas.
if (
    getenv('APP_ENV') !== 'testing' ||
    getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
    getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
) {
    fwrite(STDERR, 'Entorno no autorizado.');
    exit(1);
}

if ($argc !== 3) {
    fwrite(STDERR, 'Argumentos invalidos.');
    exit(1);
}

try {
    $app = require __DIR__ . '/../../bootstrap/app.php';

    $app->make(Kernel::class)->bootstrap();

    $firestore = new FirestoreClient([
        'projectId' => 'demo-bluepass-hu04',
        'transport' => 'rest',
    ]);

    $app->instance(
        FirestoreClient::class,
        $firestore
    );

    $staffId = $argv[1];
    $eventId = $argv[2];

    $service = $app->make(TicketAccessService::class);

    // Esperar hasta que ambos procesos esten preparados.
    echo "READY\n";
    flush();

    // Recibir el QR sin incluirlo en los argumentos del proceso.
    $input = fgets(STDIN);

    if ($input === false) {
        throw new RuntimeException(
            'No se recibio el codigo QR.'
        );
    }

    $token = rtrim($input, "\r\n");

    $result = $service->validate(
        $firestore,
        $staffId,
        $eventId,
        $token
    );

    echo json_encode(
        $result,
        JSON_THROW_ON_ERROR
    );

    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception));

    exit(1);
}