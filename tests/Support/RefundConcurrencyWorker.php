<?php

declare(strict_types=1);

use App\Services\RefundService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Impedir operaciones contra Firebase real.
if (
    getenv('APP_ENV') !== 'testing' ||
    getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
    getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
) {
    fwrite(STDERR, 'Entorno de pruebas no autorizado.');
    exit(1);
}

try {
    if ($argc !== 6) {
        throw new RuntimeException(
            'Argumentos invalidos.'
        );
    }

    [
        $script,
        $operation,
        $uid,
        $resourceId,
        $barrier,
        $workerNumber,
    ] = $argv;

    foreach ([$uid, $resourceId] as $id) {
        if (
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) !== 1
        ) {
            throw new RuntimeException(
                'Identificador invalido.'
            );
        }
    }

    if (!in_array(
        $operation,
        [
            'create',
            'create_different',
            'approve',
            'reject',
        ],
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
            'bluepass-refunds-'
        ) ||
        !in_array($workerNumber, ['1', '2'], true)
    ) {
        throw new RuntimeException(
            'Sincronizacion invalida.'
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

    $service = $app->make(
        RefundService::class
    );

    $service->ensureEnabled($firestore);

    $role = in_array(
        $operation,
        ['create', 'create_different'],
        true
    ) ? 'customer' : 'admin';

    $profile = $firestore
        ->collection('users')
        ->document($uid)
        ->snapshot();

    if (
        !$profile->exists() ||
        ($profile->data()['authSubject'] ?? null) !== $uid ||
        ($profile->data()['role'] ?? null) !== $role ||
        ($profile->data()['status'] ?? null) !== 'active'
    ) {
        throw new RuntimeException(
            'Usuario de prueba no autorizado.'
        );
    }

    // Esperar a que ambos procesos esten preparados.
    $readyFile = $barrier
        . DIRECTORY_SEPARATOR
        . 'ready-' . $workerNumber;

    if (
        file_put_contents(
            $readyFile,
            'ready'
        ) === false
    ) {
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

    try {
        $result = match ($operation) {
            'create' => $service->create(
                $firestore,
                $uid,
                $resourceId,
                'Solicito la devolucion de mi pedido.'
            ),

            'create_different' => $service->create(
                $firestore,
                $uid,
                $resourceId,
                'Presento un motivo diferente de devolucion.'
            ),

            'approve' => $service->decide(
                $firestore,
                $uid,
                $resourceId,
                'approved',
                'Solicitud revisada administrativamente.'
            ),

            'reject' => $service->decide(
                $firestore,
                $uid,
                $resourceId,
                'rejected',
                'Solicitud rechazada durante la revision.'
            ),
        };

        echo json_encode([
            'operation' => $operation,
            'actorId' => $uid,
            'httpStatus' => $result['code'] ?? 200,
            'body' => $result,
        ], JSON_THROW_ON_ERROR);

        exit(0);

    } catch (DomainException $exception) {
        echo json_encode([
            'operation' => $operation,
            'actorId' => $uid,
            'httpStatus' => $exception->getCode(),
            'body' => [
                'message' => $exception->getMessage(),
            ],
        ], JSON_THROW_ON_ERROR);

        exit(0);

    } catch (
        \Google\Cloud\Core\Exception\AbortedException $exception
    ) {
        echo json_encode([
            'operation' => $operation,
            'actorId' => $uid,
            'httpStatus' => 503,
            'body' => [
                'message' => 'Conflicto transaccional.',
            ],
        ], JSON_THROW_ON_ERROR);

        exit(0);
    }

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        get_class($exception)
        . ': '
        . $exception->getMessage()
    );

    exit(1);
}