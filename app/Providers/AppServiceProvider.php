<?php

declare(strict_types=1);

namespace App\Providers;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Registrar los servicios centrales de BluePass.
     */
    public function register(): void
    {
        $this->app->singleton(
            FirestoreClient::class,
            function ($app): FirestoreClient {

                $emulatorHost = getenv(
                    'FIRESTORE_EMULATOR_HOST'
                );

                $environmentProject = getenv(
                    'GOOGLE_CLOUD_PROJECT'
                );

                /*
                |--------------------------------------------------------------------------
                | Firestore Emulator
                |--------------------------------------------------------------------------
                */

                if (
                    $emulatorHost !== false &&
                    $emulatorHost !== ''
                ) {
                    if (
                        $emulatorHost !== '127.0.0.1:8080' ||
                        $environmentProject !== 'demo-bluepass-hu04'
                    ) {
                        throw new RuntimeException(
                            'La configuración de Firestore Emulator no está autorizada.'
                        );
                    }

                    if (!$app->environment('local', 'testing')) {
                        throw new RuntimeException(
                            'Firestore Emulator solo está permitido en desarrollo y pruebas.'
                        );
                    }

                    return new FirestoreClient([
                        'projectId' => 'demo-bluepass-hu04',
                        'transport' => 'rest',
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Protección del entorno de pruebas
                |--------------------------------------------------------------------------
                */

                if ($app->environment('testing')) {
                    throw new RuntimeException(
                        'El entorno de pruebas requiere Firestore Emulator.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Credenciales
                |--------------------------------------------------------------------------
                */

                $configuredPath = $app['config']->get(
                    'firebase.projects.app.credentials'
                );

                if (
                    !is_string($configuredPath) ||
                    trim($configuredPath) === ''
                ) {
                    throw new RuntimeException(
                        'No se configuró la ruta de credenciales de Firebase.'
                    );
                }

                $credentialsPath = base_path($configuredPath);

                if (
                    !is_file($credentialsPath) ||
                    !is_readable($credentialsPath)
                ) {
                    throw new RuntimeException(
                        'No se encontró el archivo de credenciales de Firebase.'
                    );
                }

                $contents = file_get_contents(
                    $credentialsPath
                );

                if ($contents === false) {
                    throw new RuntimeException(
                        'No fue posible leer las credenciales de Firebase.'
                    );
                }

                $credentials = json_decode(
                    $contents,
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );

                if (
                    !is_array($credentials) ||
                    ($credentials['type'] ?? null) !== 'service_account' ||
                    !is_string($credentials['project_id'] ?? null) ||
                    trim($credentials['project_id']) === '' ||
                    !is_string($credentials['client_email'] ?? null) ||
                    trim($credentials['client_email']) === '' ||
                    !is_string($credentials['private_key'] ?? null) ||
                    trim($credentials['private_key']) === ''
                ) {
                    throw new RuntimeException(
                        'Las credenciales de Firebase no son válidas.'
                    );
                }

                $projectId = $credentials['project_id'];

                if (
                    $environmentProject !== false &&
                    $environmentProject !== '' &&
                    $environmentProject !== $projectId
                ) {
                    throw new RuntimeException(
                        'El proyecto configurado no coincide con las credenciales de Firebase.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Transporte configurable
                |--------------------------------------------------------------------------
                */

                $transport = $app['config']->get(
                    'performance.firestore.transport',
                    'rest'
                );

                if (
                    !is_string($transport) ||
                    !in_array(
                        $transport,
                        ['rest', 'grpc'],
                        true
                    )
                ) {
                    throw new RuntimeException(
                        'El transporte de Firestore no es válido.'
                    );
                }

                if (
                    $transport === 'grpc' &&
                    !extension_loaded('grpc')
                ) {
                    throw new RuntimeException(
                        'El transporte gRPC requiere la extensión correspondiente.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Autenticación del servidor
                |--------------------------------------------------------------------------
                */

                $auth = new ServiceAccountCredentials(
                    [
                        'https://www.googleapis.com/auth/cloud-platform',
                    ],
                    $credentials
                );

                $useSelfSignedJwt = $app['config']->get(
                    'performance.firestore.self_signed_jwt',
                    false
                );

                if (!is_bool($useSelfSignedJwt)) {
                    throw new RuntimeException(
                        'La configuración de autenticación de Firestore no es válida.'
                    );
                }

                if ($useSelfSignedJwt) {
                    if (
                        !method_exists(
                            $auth,
                            'useJwtAccessWithScope'
                        )
                    ) {
                        throw new RuntimeException(
                            'La versión instalada del SDK no admite JWT de servicio.'
                        );
                    }

                    $auth->useJwtAccessWithScope();
                }

                /*
                |--------------------------------------------------------------------------
                | Cliente único de Firestore
                |--------------------------------------------------------------------------
                */

                return new FirestoreClient([
                    'projectId' => $projectId,
                    'credentials' => $auth,
                    'transport' => $transport,
                ]);
            }
        );
    }

    /**
     * Configurar los límites de solicitudes de la API.
     */
    public function boot(): void
    {
        RateLimiter::for(
            'bluepass-auth',
            function (Request $request) {
                return Limit::perMinute(10)
                    ->by($request->ip() ?? 'unknown');
            }
        );

        RateLimiter::for(
            'bluepass-api',
            function (Request $request) {
                return Limit::perMinute(60)
                    ->by($request->ip() ?? 'unknown');
            }
        );
    }
}