<?php

use App\Http\Controllers\Api\EventStaffReactivationController;
use App\Services\FirestoreTransactionService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Ejecutar exclusivamente en el entorno de pruebas.
if (
    getenv('APP_ENV') !== 'testing' ||
    getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
    getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
) {
    fwrite(
        STDERR,
        "Estas pruebas requieren Firestore Emulator.\n"
    );

    exit(1);
}

try {
    $adminId = $argv[1] ?? '';
    $eventId = $argv[2] ?? '';
    $staffId = $argv[3] ?? '';

    foreach ([$adminId, $eventId, $staffId] as $id) {
        if (
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) !== 1
        ) {
            throw new RuntimeException(
                'Identificador no valido.'
            );
        }
    }

    $app = require dirname(__DIR__, 2)
        . '/bootstrap/app.php';

    $app->make(Kernel::class)->bootstrap();

    $firestore = new FirestoreClient([
        'projectId' => 'demo-bluepass-hu04',
        'transport' => 'rest',
    ]);

    $app->instance(
        FirestoreClient::class,
        $firestore
    );

    $request = Request::create(
        "/api/events/$eventId/staff/$staffId/reactivate",
        'PATCH'
    );

    $request->headers->set(
        'Accept',
        'application/json'
    );

    $request->attributes->set(
        'firebase_uid',
        $adminId
    );

    $request->attributes->set(
        'firebase_role',
        'admin'
    );

    $controller = $app->make(
        EventStaffReactivationController::class
    );

    $transactions = $app->make(
        FirestoreTransactionService::class
    );

    // Esperar la señal del proceso principal.
    echo "READY\n";

    flush();

    $signal = fgets(STDIN);

    if (
        $signal === false ||
        trim($signal) !== 'START'
    ) {
        throw new RuntimeException(
            'No se recibio la señal de inicio.'
        );
    }

    $response = $controller->update(
        $request,
        $eventId,
        $staffId,
        $firestore,
        $transactions
    );

    echo json_encode([
        'httpStatus' => $response->getStatusCode(),
        'body' => $response->getData(true),
    ], JSON_THROW_ON_ERROR);

    exit(0);

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        get_class($exception) .
        ': ' .
        $exception->getMessage() .
        "\n"
    );

    exit(1);
}