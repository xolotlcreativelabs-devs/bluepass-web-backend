<?php

use App\Services\MultiTicketIssuanceService;
use App\Services\PresentialPaymentService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Impedir operaciones contra Firebase real.
if (
    getenv('APP_ENV') !== 'testing' ||
    getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
    getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
) {
    fwrite(STDERR, 'Entorno no autorizado.');
    exit(1);
}

if ($argc !== 5) {
    fwrite(STDERR, 'Argumentos invalidos.');
    exit(1);
}

try {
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

    config([
        'mail.default' => 'array',
        'bluepass.purchase_emails_enabled' => false,
    ]);

    $sellerId = $argv[1];
    $eventId = $argv[2];
    $orderId = $argv[3];

    $input = json_decode(
        base64_decode($argv[4], true),
        true,
        16,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($input)) {
        throw new RuntimeException(
            'Datos de cobro invalidos.'
        );
    }

    // Esperar a que ambos procesos esten preparados.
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

    $result = $app->make(
        PresentialPaymentService::class
    )->confirm(
        $sellerId,
        $eventId,
        $orderId,
        $input,
        $app->make(
            MultiTicketIssuanceService::class
        )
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
        'code' => $exception->getCode(),
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);

    exit(0);
}