<?php

declare(strict_types=1);

use App\Services\CommercialSeatMapEnvironment;
use App\Services\SeatMapPresentialEnvironment;
use App\Services\SeatMapPresentialOrderService;
use App\Services\SeatMapReservationService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    if (
        getenv('APP_ENV') !== 'testing' ||
        getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
        getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
    ) {
        throw new RuntimeException(
            'Safe Firestore Emulator required.'
        );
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

    if (!CommercialSeatMapEnvironment::isSafe($firestore)) {
        throw new RuntimeException(
            'Unsafe commercial environment.'
        );
    }

    $request = json_decode(
        base64_decode($argv[1] ?? '', true),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $barrier = $argv[2] ?? '';
    $number = $argv[3] ?? '';

    if (
        !is_array($request) ||
        !is_dir($barrier) ||
        !str_starts_with(
            basename($barrier),
            'bluepass-seat-race-'
        ) ||
        !in_array($number, ['1', '2'], true)
    ) {
        throw new RuntimeException(
            'Invalid concurrency request.'
        );
    }

    foreach (['eventId', 'sellerId', 'buyerId'] as $field) {
        if (
            !is_string($request[$field] ?? null) ||
            !preg_match(
                '/^presencial-test-[A-Za-z0-9_-]{1,100}$/D',
                $request[$field]
            )
        ) {
            throw new RuntimeException(
                'Invalid test identifier: ' . $field
            );
        }
    }

    if (!in_array(
        $request['channel'] ?? null,
        ['online', 'presencial'],
        true
    )) {
        throw new RuntimeException('Invalid channel.');
    }

    config([
        'bluepass.service_fee_percent' => '5',
        'seat_maps.presential_enabled' => true,
        'seat_maps.customer_api_enabled' => true,
        'mail.default' => 'array',
    ]);

    if (
        $request['channel'] === 'presencial' &&
        !SeatMapPresentialEnvironment::isEnabled($firestore)
    ) {
        throw new RuntimeException(
            'Presential simulation is not enabled.'
        );
    }

    $ready = $barrier . DIRECTORY_SEPARATOR
        . 'ready-' . $number;

    $start = $barrier . DIRECTORY_SEPARATOR
        . 'start';

    if (file_put_contents($ready, 'ready') === false) {
        throw new RuntimeException(
            'Cannot create synchronization marker.'
        );
    }

    $deadline = microtime(true) + 40;

    while (true) {
        clearstatcache(true, $start);

        if (is_file($start)) {
            break;
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException(
                'Synchronization timeout.'
            );
        }

        usleep(10000);
    }

    $input = [
        'mapRevision' => 1,
        'items' => $request['items'],
    ];

    if ($request['channel'] === 'online') {
        $result = app(
            SeatMapReservationService::class
        )->create(
            $firestore,
            $request['buyerId'],
            $request['eventId'],
            $request['key'],
            $input
        );
    } else {
        $input['buyerMode'] = 'registered';
        $input['buyerId'] = $request['buyerId'];

        $result = app(
            SeatMapPresentialOrderService::class
        )->create(
            $firestore,
            $request['sellerId'],
            $request['eventId'],
            $request['key'],
            $input
        );
    }

    $result['channel'] = $request['channel'];
    $result['workerBuyerId'] = $request['buyerId'];
    $result['workerKey'] = $request['key'];

    echo json_encode(
        $result,
        JSON_THROW_ON_ERROR
    );

    exit(0);

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        get_class($exception) . ': ' .
            $exception->getMessage() . PHP_EOL .
            $exception->getTraceAsString()
    );

    exit(1);
}