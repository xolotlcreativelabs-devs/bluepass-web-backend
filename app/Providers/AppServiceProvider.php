<?php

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
     * Registrar la conexión con Firestore.
     */
    public function register(): void
    {
        $this->app->singleton(FirestoreClient::class, function ($app) {

            $emulatorHost = getenv('FIRESTORE_EMULATOR_HOST');

            $environmentProject = getenv('GOOGLE_CLOUD_PROJECT');

            // Detectar si se está utilizando Firestore Emulator.
            if (
                $emulatorHost !== false &&
                $emulatorHost !== ''
            ) {
                // Permitir únicamente el emulador autorizado.
                if (
                    $emulatorHost !== '127.0.0.1:8080' ||
                    $environmentProject !== 'demo-bluepass-hu04'
                ) {
                    throw new RuntimeException(
                        'La configuración de Firestore Emulator no está autorizada.'
                    );
                }

                // No permitir el emulador en producción.
                if (!$app->environment('local', 'testing')) {
                    throw new RuntimeException(
                        'Firestore Emulator solo está permitido en desarrollo y pruebas.'
                    );
                }

                // Conectar al emulador sin utilizar credenciales reales.
                return new FirestoreClient([
                    'projectId' => 'demo-bluepass-hu04',
                    'transport' => 'rest',
                ]);
            }

            // Impedir que las pruebas utilicen Firebase real.
            if ($app->environment('testing')) {
                throw new RuntimeException(
                    'El entorno de pruebas requiere Firestore Emulator.'
                );
            }

            // Obtener y validar la ruta de las credenciales.
            $configuredPath = $app['config']->get(
                'firebase.projects.app.credentials'
            );

            if (
                !is_string($configuredPath) ||
                $configuredPath === ''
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

            // Cargar y validar las credenciales.
            $credentials = json_decode(
                file_get_contents($credentialsPath),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (
                !is_array($credentials) ||
                !is_string($credentials['project_id'] ?? null) ||
                trim($credentials['project_id']) === ''
            ) {
                throw new RuntimeException(
                    'Las credenciales de Firebase no contienen un project_id válido.'
                );
            }

            $projectId = $credentials['project_id'];

            // Evitar conexiones con proyectos contradictorios.
            if (
                $environmentProject !== false &&
                $environmentProject !== '' &&
                $environmentProject !== $projectId
            ) {
                throw new RuntimeException(
                    'El proyecto configurado no coincide con las credenciales de Firebase.'
                );
            }

            $auth = new ServiceAccountCredentials(
                ['https://www.googleapis.com/auth/cloud-platform'],
                $credentials
            );

            // Conectar Firebase real mediante REST.
            return new FirestoreClient([
                'projectId' => $projectId,
                'credentials' => $auth,
                'transport' => 'rest',
            ]);
        });
    }

    /**
     * Configurar los límites de solicitudes de la API.
     */
    public function boot(): void
    {
        // Limitar las solicitudes de autenticación.
        RateLimiter::for('bluepass-auth', function (Request $request) {
            return Limit::perMinute(10)
                ->by($request->ip() ?? 'unknown');
        });

        // Limitar las solicitudes de consulta y actualización de perfiles.
        RateLimiter::for('bluepass-api', function (Request $request) {
            return Limit::perMinute(60)
                ->by($request->ip() ?? 'unknown');
        });
    }
}