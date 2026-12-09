<?php

use App\Services\TicketIssuanceService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';

// Ejecutar exclusivamente en el entorno de pruebas.
if (
    getenv('APP_ENV') !== 'testing' ||
    getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
    getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
) {
    fwrite(STDERR, 'Entorno de pruebas no autorizado.');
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

    $app->instance(FirestoreClient::class, $firestore);

    config(['mail.default' => 'array']);

    $orderId = $argv[1];
    $reference = $argv[2];

    $order = $firestore
        ->collection('orders')
        ->document($orderId)
        ->snapshot();

    if (
        !$order->exists() ||
        ($order->data()['channel'] ?? null) !== 'presencial'
    ) {
        throw new RuntimeException(
            'El pedido presencial no existe.'
        );
    }

    // Simular la llamada interna posterior a un pago verificado.
    // No representa un cobro real.
    $result = $app->make(TicketIssuanceService::class)
        ->issueForVerifiedPayment(
            $orderId,
            $reference
        );

    echo json_encode([
        'success' => true,
        'result' => $result,
    ], JSON_THROW_ON_ERROR);

    exit(0);
} catch (Throwable $exception) {
    echo json_encode([
        'success' => false,
        'errorClass' => get_class($exception),
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);

    exit(0);
}