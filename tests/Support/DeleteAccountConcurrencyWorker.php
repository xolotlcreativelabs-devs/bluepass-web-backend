<?php

declare(strict_types=1);

use App\Http\Controllers\Api\DeleteAccountController;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    if (
        getenv('APP_ENV') !== 'testing' ||
        getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
        getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
    ) {
        throw new RuntimeException('Entorno no autorizado.');
    }

    if ($argc !== 3) {
        throw new RuntimeException('Argumentos invalidos.');
    }

    [, $uid, $barrier] = $argv;

    if (
        preg_match('/^delete-account-test-[a-f0-9]{24}$/D', $uid) !== 1 ||
        !is_dir($barrier)
    ) {
        throw new RuntimeException('Datos de prueba invalidos.');
    }

    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';

    $app->make(Kernel::class)->bootstrap();

    if (!$app->environment('testing')) {
        throw new RuntimeException('Entorno Laravel incorrecto.');
    }

    $firestore = new FirestoreClient([
        'projectId' => 'demo-bluepass-hu04',
        'transport' => 'rest',
    ]);

    $app->instance(FirestoreClient::class, $firestore);

    $token = Mockery::mock(UnencryptedToken::class);

    $token->shouldReceive('claims')->andReturn(
        new DataSet([
            'sub' => $uid,
            'auth_time' => time(),
        ], '')
    );

    $auth = Mockery::mock(Auth::class);

    $auth->shouldReceive('verifyIdToken')
        ->once()
        ->with('simulated-test-token', true)
        ->andReturn($token);

    $deleted = false;

    $auth->shouldReceive('deleteUser')
        ->with($uid)
        ->atMost()
        ->once()
        ->andReturnUsing(function () use (&$deleted): void {
            $deleted = true;
        });

    $auth->shouldReceive('getUser')
        ->with($uid)
        ->atMost()
        ->once()
        ->andReturnUsing(function () use (&$deleted) {
            if (!$deleted) {
                throw new RuntimeException(
                    'Deletion was not executed'
                );
            }

            throw new \Kreait\Firebase\Exception\Auth\UserNotFound(
                'Identity deleted'
            );
        });

    $request = Request::create('/api/users/me', 'DELETE');

    $request->headers->set(
        'Authorization',
        'Bearer simulated-test-token'
    );

    $request->attributes->set('firebase_uid', $uid);

    $request->attributes->set('firebase_profile', [
        'role' => 'admin',
        'status' => 'active',
    ]);

    $ready = $barrier . DIRECTORY_SEPARATOR . 'ready-' . $uid;

    if (file_put_contents($ready, 'ready') === false) {
        throw new RuntimeException('Error preparando worker.');
    }

    $start = $barrier . DIRECTORY_SEPARATOR . 'start';
    $deadline = microtime(true) + 30;

    while (true) {
        clearstatcache(true, $start);

        if (is_file($start)) {
            break;
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Tiempo de espera agotado.');
        }

        usleep(10000);
    }

    $response = (new DeleteAccountController())->destroy(
        $request,
        $auth,
        $firestore
    );

    Mockery::close();

    echo json_encode([
        'uid' => $uid,
        'httpStatus' => $response->getStatusCode(),
        'authDeleted' => $deleted,
        'body' => json_decode($response->getContent(), true),
    ], JSON_THROW_ON_ERROR);

    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception) . ': ' . $exception->getMessage());
    exit(1);
}
