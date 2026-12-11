<?php

declare(strict_types=1);

use App\Http\Controllers\Api\SellerTicketTypeUpdateController;
use App\Services\MultiTicketReservationService;
use App\Services\MultiTicketSelectionValidator;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Proteger Firebase real.
if (
    getenv('APP_ENV') !== 'testing' ||
    getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
    getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
) {
    fwrite(STDERR, 'Entorno de pruebas no autorizado.');
    exit(1);
}

try {
    if ($argc !== 7) {
        throw new RuntimeException(
            'Argumentos invalidos.'
        );
    }

    [
        $script,
        $operation,
        $eventId,
        $userId,
        $typeId,
        $barrier,
        $workerNumber,
    ] = $argv;

    foreach ([$eventId, $userId, $typeId] as $id) {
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

    if (!in_array(
        $operation,
        ['reduce', 'reserve', 'deactivate', 'increase'],
        true
    )) {
        throw new RuntimeException(
            'Operacion no reconocida.'
        );
    }

    if (
        !is_dir($barrier) ||
        !str_starts_with(
            basename($barrier),
            'bluepass-hu18-'
        ) ||
        !in_array($workerNumber, ['1', '2'], true)
    ) {
        throw new RuntimeException(
            'Sincronizacion no valida.'
        );
    }

    $app = require dirname(__DIR__, 2)
        . '/bootstrap/app.php';

    $app->make(Kernel::class)->bootstrap();

    if (!$app->environment('testing')) {
        throw new RuntimeException(
            'Entorno no autorizado.'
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

    $user = $firestore
        ->collection('users')
        ->document($userId)
        ->snapshot();

    $expectedRole = $operation === 'reserve'
        ? 'customer'
        : 'seller';

    if (
        !$user->exists() ||
        ($user->data()['role'] ?? null) !== $expectedRole ||
        ($user->data()['status'] ?? null) !== 'active' ||
        ($user->data()['authSubject'] ?? null) !== $userId
    ) {
        throw new RuntimeException(
            'Usuario de prueba no autorizado.'
        );
    }

    // Esperar a que ambos procesos esten preparados.
    $readyFile = $barrier
        . DIRECTORY_SEPARATOR
        . 'ready-' . $workerNumber;

    if (file_put_contents($readyFile, 'ready') === false) {
        throw new RuntimeException(
            'No fue posible preparar el proceso.'
        );
    }

    $startFile = $barrier
        . DIRECTORY_SEPARATOR
        . 'start';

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

    if ($operation === 'reserve') {
        $service = new MultiTicketReservationService(
            $firestore,
            new MultiTicketSelectionValidator()
        );

        $result = $service->create(
            $eventId,
            $userId,
            [
                'items' => [
                    [
                        'ticketTypeId' => $typeId,
                        'quantity' => 5,
                    ],
                ],
            ]
        );

        echo json_encode([
            'operation' => $operation,
            'httpStatus' => $result['code'] ?? null,
            'body' => $result,
        ], JSON_THROW_ON_ERROR);

        exit(0);
    }

    $parameters = match ($operation) {
        'reduce' => ['capacity' => 12],
        'increase' => ['capacity' => 200],
        'deactivate' => ['status' => 'inactive'],
    };

    $request = Request::create(
        '/api/events/' . $eventId
            . '/ticket-types/' . $typeId,
        'PATCH',
        $parameters
    );

    $request->headers->set(
        'Accept',
        'application/json'
    );

    $request->attributes->set(
        'firebase_uid',
        $userId
    );

    $request->attributes->set(
        'firebase_role',
        'seller'
    );

    $request->attributes->set(
        'firebase_profile',
        $user->data()
    );

    $response = $app->make(
        SellerTicketTypeUpdateController::class
    )->update(
        $request,
        $eventId,
        $typeId,
        $firestore
    );

    echo json_encode([
        'operation' => $operation,
        'httpStatus' => $response->getStatusCode(),
        'body' => $response->getData(true),
    ], JSON_THROW_ON_ERROR);

    exit(0);

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        get_class($exception)
            . ': '
            . $exception->getMessage()
    );

    exit(1);
}