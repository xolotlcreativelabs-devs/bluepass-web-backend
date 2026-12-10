<?php

use App\Services\PresentialPurchaseClaimService;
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

    $uid = $argv[1];
    $orderId = $argv[3];

    $input = json_decode(
        base64_decode($argv[4], true),
        true,
        16,
        JSON_THROW_ON_ERROR
    );

    $code = $input['claimCode'] ?? null;

    if (!is_string($code)) {
        throw new RuntimeException(
            'Codigo de prueba invalido.'
        );
    }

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

    $count = $app->make(
        PresentialPurchaseClaimService::class
    )->claimAnonymous(
        $uid,
        $orderId,
        $code
    );

    echo json_encode([
        'success' => true,
        'uid' => $uid,
        'claimedTickets' => $count,
    ], JSON_THROW_ON_ERROR);

    exit(0);

} catch (Throwable $exception) {
    echo json_encode([
        'success' => false,
        'errorClass' => get_class($exception),
        'code' => $exception->getCode(),
    ], JSON_THROW_ON_ERROR);

    exit(0);
}
