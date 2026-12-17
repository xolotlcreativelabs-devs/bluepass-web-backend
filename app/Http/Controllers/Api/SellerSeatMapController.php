<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SeatMapService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class SellerSeatMapController extends Controller
{
    public function show(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        SeatMapService $service
    ): JsonResponse {
        return $this->handle(
            $request,
            $eventId,
            $firestore,
            $service,
            false
        );
    }

    public function save(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        SeatMapService $service
    ): JsonResponse {
        return $this->handle(
            $request,
            $eventId,
            $firestore,
            $service,
            true
        );
    }

    private function handle(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        SeatMapService $service,
        bool $write
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (
            !is_string($uid) ||
            !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $uid)
        ) {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if ($role !== 'seller') {
            return $this->respond([
                'message' => 'No tienes permisos.',
            ], 403);
        }

        if (!preg_match(
            '/\A[A-Za-z0-9_-]{1,128}\z/',
            $eventId
        )) {
            return $this->respond([
                'message' => 'El evento no existe.',
            ], 404);
        }

        if (
            $request->query() !== [] ||
            $request->files->count() > 0
        ) {
            return $this->respond([
                'message' => 'Parametros no permitidos.',
            ], 422);
        }

        if ($write && !$request->isJson()) {
            return $this->respond([
                'message' => 'Se requiere una solicitud JSON.',
            ], 415);
        }

        if (strlen($request->getContent()) > 250000) {
            return $this->respond([
                'message' => 'El croquis supera el limite permitido.',
            ], 413);
        }

        try {
            if ($write) {
                $result = $service->save(
                    $firestore,
                    $uid,
                    $eventId,
                    $request->json()->all()
                );
            } else {
                if ($request->all() !== []) {
                    return $this->respond([
                        'message' => 'Parametros no permitidos.',
                    ], 422);
                }

                $result = $service->show(
                    $firestore,
                    $uid,
                    $eventId
                );
            }

            $code = $result['code'];

            unset($result['code']);

            return $this->respond(
                $result,
                $code
            );

        } catch (ValidationException $exception) {
            return $this->respond([
                'message' => 'El croquis contiene datos invalidos.',
                'errors' => $exception->errors(),
            ], 422);

        } catch (Throwable $exception) {
            Log::error(
                'Error al gestionar croquis BluePass',
                [
                    'eventId' => $eventId,
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible gestionar el croquis.',
            ], 500);
        }
    }

    private function respond(
        array $data,
        int $status
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}