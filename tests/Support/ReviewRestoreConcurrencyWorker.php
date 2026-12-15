<?php

declare(strict_types=1);

use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    // Impedir conexiones con Firebase real.
    if (
        getenv('APP_ENV') !== 'testing' ||
        getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
        getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
    ) {
        throw new RuntimeException(
            'Este proceso requiere Firestore Emulator.'
        );
    }

    if ($argc !== 4) {
        throw new InvalidArgumentException(
            'Se requieren administrador, evento y resena.'
        );
    }

    [$script, $adminId, $eventId, $reviewId] = $argv;

    foreach ([$adminId, $eventId, $reviewId] as $id) {
        if (
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) !== 1 ||
            !str_starts_with(
                $id,
                'review-restore-concurrency-'
            )
        ) {
            throw new InvalidArgumentException(
                'Identificador de prueba no valido.'
            );
        }
    }

    $app = require dirname(__DIR__, 2) .
        '/bootstrap/app.php';

    $kernel = $app->make(Kernel::class);

    $kernel->bootstrap();

    if (!$app->environment('testing')) {
        throw new RuntimeException(
            'El entorno Laravel no es de pruebas.'
        );
    }

    $firestore = new FirestoreClient([
        'projectId' => 'demo-bluepass-hu04',
        'transport' => 'rest',
    ]);

    if (
        $firestore->collection('events')->name() !==
        'projects/demo-bluepass-hu04/databases/(default)/documents/events'
    ) {
        throw new RuntimeException(
            'Proyecto Firestore no autorizado.'
        );
    }

    $app->instance(
        FirestoreClient::class,
        $firestore
    );

    // Simular exclusivamente la autenticacion de Firebase.
    $token = Mockery::mock(
        UnencryptedToken::class
    );

    $token->shouldReceive('claims')
        ->andReturn(
            new DataSet([
                'sub' => $adminId,
                'auth_time' => time() - 60,
            ], '')
        );

    $user = UserRecord::fromResponseData([
        'localId' => $adminId,
        'email' => $adminId . '@example.test',
        'emailVerified' => true,
        'disabled' => false,
        'createdAt' => '2026-12-14T12:00:00Z',
    ]);

    $auth = Mockery::mock(Auth::class);

    $auth->shouldReceive('verifyIdToken')
        ->with('review-restore-concurrency-token', false)
        ->andReturn($token);

    $auth->shouldReceive('getUser')
        ->with($adminId)
        ->andReturn($user);

    $app->instance(Auth::class, $auth);

    // Esperar hasta que ambos procesos esten preparados.
    fwrite(STDOUT, "READY\n");

    fflush(STDOUT);

    $signal = fgets(STDIN);

    if (
        $signal === false ||
        trim($signal) !== 'START'
    ) {
        throw new RuntimeException(
            'No se recibio la senal de inicio.'
        );
    }

    $request = Request::create(
        '/api/admin/events/' .
            $eventId .
            '/reviews/' .
            $reviewId .
            '/restore',
        'PATCH',
        [],
        [],
        [],
        [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' =>
                'Bearer review-restore-concurrency-token',
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
        ],
        '{}'
    );

    // Ejecutar el endpoint real mediante el kernel HTTP.
    $response = $kernel->handle($request);

    $body = json_decode(
        $response->getContent(),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $kernel->terminate(
        $request,
        $response
    );

    Mockery::close();

    fwrite(
        STDOUT,
        json_encode([
            'httpStatus' => $response->getStatusCode(),
            'adminId' => $adminId,
            'body' => $body,
        ], JSON_THROW_ON_ERROR) . PHP_EOL
    );

    exit(0);

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        get_class($exception) .
            ': ' .
            $exception->getMessage() .
            PHP_EOL
    );

    exit(1);
}