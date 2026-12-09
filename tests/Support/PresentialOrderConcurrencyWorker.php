<?php

use App\Services\PresentialOrderService;
use App\Services\MultiTicketReservationService;
use App\Services\MultiTicketSelectionValidator;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';

// Impedir conexiones fuera del emulador.
if (
    getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
    getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
) {
    fwrite(STDERR, 'Firestore Emulator no configurado.');
    exit(1);
}

if ($argc !== 7) {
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

    config(['bluepass.service_fee_percent' => '5']);

    [
        $script,
        $mode,
        $eventId,
        $sellerId,
        $buyerId,
        $key,
        $quantity,
    ] = $argv;

    $items = [
        [
            'ticketTypeId' => 'general',
            'quantity' => (int) $quantity,
        ],
    ];

    if ($mode === 'presencial') {
        $result = $app->make(PresentialOrderService::class)
            ->create(
                $firestore,
                $sellerId,
                $eventId,
                $key,
                [
                    'buyerId' => $buyerId,
                    'items' => $items,
                ]
            );
    } elseif ($mode === 'online') {
        $service = new MultiTicketReservationService(
            $firestore,
            new MultiTicketSelectionValidator()
        );

        $result = $service->create(
            $eventId,
            $buyerId,
            ['items' => $items]
        );
    } else {
        throw new InvalidArgumentException('Operacion invalida.');
    }

    echo json_encode([
        'mode' => $mode,
        'result' => $result,
    ], JSON_THROW_ON_ERROR);

    exit(0);
} catch (Throwable $exception) {
    fwrite(
        STDERR,
        get_class($exception) . ': ' . $exception->getMessage()
    );

    exit(1);
}