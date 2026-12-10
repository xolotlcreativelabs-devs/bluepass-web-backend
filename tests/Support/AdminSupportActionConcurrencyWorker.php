<?php

use App\Http\Controllers\Api\AdminSupportActionController;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Impedir conexiones con Firebase real.
if (
    getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
    getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04' ||
    getenv('APP_ENV') !== 'testing'
) {
    fwrite(
        STDERR,
        "Estas pruebas requieren Firestore Emulator.\n"
    );

    exit(1);
}

try {
    $app = require dirname(__DIR__, 2)
        . '/bootstrap/app.php';

    $app->make(Kernel::class)->bootstrap();

    if (!$app->environment('testing')) {
        throw new RuntimeException(
            'Entorno de pruebas no autorizado.'
        );
    }

    $adminId = $argv[1] ?? '';
    $supportId = $argv[2] ?? '';
    $status = $argv[3] ?? '';
    $note = $argv[4] ?? '';
    $barrier = $argv[5] ?? '';
    $workerNumber = $argv[6] ?? '';

    foreach ([$adminId, $supportId] as $id) {
        if (
            preg_match(
                '/\Ahu15-concurrency-[A-Za-z0-9_-]{1,100}\z/',
                $id
            ) !== 1
        ) {
            throw new RuntimeException(
                'Identificador de prueba no valido.'
            );
        }
    }

    if (!in_array(
        $status,
        ['in_progress', 'resolved', 'closed'],
        true
    )) {
        throw new RuntimeException(
            'Estado no valido.'
        );
    }

    if (!in_array(
        $workerNumber,
        ['1', '2'],
        true
    )) {
        throw new RuntimeException(
            'Proceso no valido.'
        );
    }

    if (
        $barrier === '' ||
        !is_dir($barrier) ||
        !str_starts_with(
            basename($barrier),
            'bluepass-hu15-'
        )
    ) {
        throw new RuntimeException(
            'Directorio de sincronizacion no valido.'
        );
    }

    $firestore = new FirestoreClient([
        'projectId' => 'demo-bluepass-hu04',
        'transport' => 'rest',
    ]);

    $app->instance(
        FirestoreClient::class,
        $firestore
    );

    $snapshot = $firestore
        ->collection('users')
        ->document($adminId)
        ->snapshot();

    if (!$snapshot->exists()) {
        throw new RuntimeException(
            'Administrador inexistente.'
        );
    }

    $profile = $snapshot->data();

    if (
        ($profile['authSubject'] ?? null) !== $adminId ||
        ($profile['role'] ?? null) !== 'admin' ||
        ($profile['status'] ?? null) !== 'active'
    ) {
        throw new RuntimeException(
            'Administrador no autorizado.'
        );
    }

    $request = Request::create(
        '/api/admin/support/requests/' .
            $supportId . '/actions',
        'POST',
        [
            'status' => $status,
            'note' => $note,
        ]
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

    $request->attributes->set(
        'firebase_profile',
        $profile
    );

    // Avisar que el proceso esta preparado.
    $readyFile = $barrier .
        DIRECTORY_SEPARATOR .
        'ready-' . $workerNumber;

    if (file_put_contents(
        $readyFile,
        'ready'
    ) === false) {
        throw new RuntimeException(
            'No fue posible sincronizar el proceso.'
        );
    }

    // Esperar a que ambos procesos esten preparados.
    $startFile = $barrier .
        DIRECTORY_SEPARATOR .
        'start';

    $deadline = microtime(true) + 30;

    while (true) {
        clearstatcache(true, $startFile);

        if (is_file($startFile)) {
            break;
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException(
                'Tiempo de sincronizacion agotado.'
            );
        }

        usleep(10000);
    }

    // Ejecutar el controlador real.
    $response = $app->make(
        AdminSupportActionController::class
    )->store(
        $request,
        $supportId,
        $firestore
    );

    echo json_encode([
        'adminId' => $adminId,
        'supportId' => $supportId,
        'requestedStatus' => $status,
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