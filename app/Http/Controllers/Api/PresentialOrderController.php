<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PresentialOrderService;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class PresentialOrderController extends Controller
{
    public function store(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        PresentialOrderService $service
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!is_string($uid) || $uid === '') {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if ($role !== 'seller') {
            return $this->respond([
                'message' => 'Vendedor no autorizado.',
            ], 403);
        }

        // Mantener la operacion limitada al entorno de pruebas.
        if (
            !app()->environment(['local', 'testing']) ||
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
        ) {
            return $this->respond([
                'message' => 'La venta presencial aun no esta habilitada.',
            ], 503);
        }

        if (
            $request->query() !== [] ||
            $request->allFiles() !== [] ||
            !$request->isJson()
        ) {
            return $this->respond([
                'message' => 'Solicitud invalida.',
            ], 422);
        }

        $key = $request->header('Idempotency-Key');

        if (!is_string($key)) {
            return $this->respond([
                'message' => 'La clave de idempotencia es obligatoria.',
            ], 422);
        }

        try {
            $input = json_decode(
                $request->getContent(),
                true,
                32,
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException) {
            return $this->respond([
                'message' => 'JSON invalido.',
            ], 422);
        }

        if (!is_array($input)) {
            return $this->respond([
                'message' => 'Solicitud invalida.',
            ], 422);
        }

        try {
            $result = $service->create(
                $firestore,
                $uid,
                $eventId,
                $key,
                $input
            );

            $code = $result['code'] ?? 500;

            unset($result['code']);

            return $this->respond($result, $code);
        } catch (AbortedException) {
            return $this->respond([
                'message' => 'Conflicto temporal. Reintenta con la misma clave.',
            ], 503)->header('Retry-After', '1');
        } catch (Throwable $exception) {
            Log::error('Error al registrar venta presencial', [
                'exception' => get_class($exception),
            ]);

            return $this->respond([
                'message' => 'No fue posible registrar el pedido.',
            ], 500);
        }
    }

    private function respond(array $data, int $status): JsonResponse
    {
        return response()
            ->json($data, $status)
            ->header('Cache-Control', 'private, no-store');
    }
}