<?php

use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\EventStaffController;
use App\Http\Controllers\Api\EventStaffRevocationController;
use App\Services\AuditLogger;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Impedir conexiones con Firebase real.
if (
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
    $app = require dirname(__DIR__, 2)
        . '/bootstrap/app.php';

    $app->make(Kernel::class)->bootstrap();

    $operation = $argv[1] ?? '';

    $adminId = $argv[2] ?? '';

    $resourceId = $argv[3] ?? '';

    $value = $argv[4] ?? '';

    $firestore = new FirestoreClient([
        'projectId' => 'demo-bluepass-hu04',
        'transport' => 'rest',
    ]);

    $app->instance(
        FirestoreClient::class,
        $firestore
    );

    // Validar los identificadores recibidos.
    foreach ([
        $adminId,
        $resourceId,
        $value,
    ] as $id) {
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

    // Comprobar el perfil administrativo.
    $adminSnapshot = $firestore
        ->collection('users')
        ->document($adminId)
        ->snapshot();

    if (!$adminSnapshot->exists()) {
        throw new RuntimeException(
            'El administrador no existe.'
        );
    }

    $admin = $adminSnapshot->data();

    if (
        ($admin['authSubject'] ?? null) !== $adminId ||
        ($admin['role'] ?? null) !== 'admin' ||
        ($admin['status'] ?? null) !== 'active'
    ) {
        throw new RuntimeException(
            'Administrador no autorizado.'
        );
    }

    // Preparar los datos de la solicitud.
    $parameters = match ($operation) {
        'assign' => [
            'staffId' => $value,
        ],

        'changeRole' => [
            'role' => $value,
        ],

        'revoke' => [],

        default => throw new RuntimeException(
            'Operacion no reconocida.'
        ),
    };

    $method = $operation === 'assign'
        ? 'POST'
        : 'PATCH';

    // Simular una solicitud autenticada.
    $request = Request::create(
        '/concurrency-test',
        $method,
        $parameters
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
        $admin
    );

    // Resolver las instancias de los controladores.
    $response = match ($operation) {
        'assign' => $app->make(
            EventStaffController::class
        )->store(
            $request,
            $resourceId,
            $firestore
        ),

        'revoke' => $app->make(
            EventStaffRevocationController::class
        )->update(
            $request,
            $resourceId,
            $value,
            $firestore
        ),

        'changeRole' => $app->make(
            AdminUserController::class
        )->updateRole(
            $request,
            $resourceId,
            $firestore,
            $app->make(AuditLogger::class)
        ),
    };

    // Devolver el resultado al proceso principal.
    echo json_encode([
        'operation' => $operation,
        'adminId' => $adminId,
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