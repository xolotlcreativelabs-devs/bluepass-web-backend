<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EventAccessSetupService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class SellerEventAccessSetupController extends Controller
{
    public function __construct(
        private readonly FirestoreClient $firestore,
        private readonly EventAccessSetupService $service
    ) {
    }

    public function show(
        Request $request,
        string $eventId
    ): JsonResponse {
        return $this->handle(
            $request,
            $eventId,
            false
        );
    }

    public function save(
        Request $request,
        string $eventId
    ): JsonResponse {
        return $this->handle(
            $request,
            $eventId,
            true
        );
    }

    private function handle(
        Request $request,
        string $eventId,
        bool $write
    ): JsonResponse {
        $uid = $request->attributes->get(
            'firebase_uid'
        );

        $role = $request->attributes->get(
            'firebase_role'
        );

        if (
            !is_string($uid) ||
            !preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $uid
            )
        ) {
            return $this->response([
                'message' => 'Autenticacion requerida.',
            ], 401);
        }

        if ($role !== 'seller') {
            return $this->response([
                'message' => 'Acceso no autorizado.',
            ], 403);
        }

        if (!preg_match(
            '/^[A-Za-z0-9_-]{1,150}$/D',
            $eventId
        )) {
            return $this->response([
                'message' => 'Evento no encontrado.',
            ], 404);
        }

        if (
            $request->query->count() > 0 ||
            count($request->allFiles()) > 0
        ) {
            return $this->response([
                'message' => 'Parametros no autorizados.',
            ], 422);
        }

        if (!$write && trim($request->getContent()) !== '') {
            return $this->response([
                'message' => 'Contenido no autorizado.',
            ], 422);
        }

        if ($write && !$request->isJson()) {
            return $this->response([
                'message' => 'Se requiere contenido JSON.',
            ], 415);
        }

        if (strlen($request->getContent()) > 10000) {
            return $this->response([
                'message' => 'Solicitud demasiado grande.',
            ], 413);
        }

        try {
            if ($write) {
                $input = json_decode(
                    $request->getContent(),
                    true
                );

                if (
                    json_last_error() !== JSON_ERROR_NONE ||
                    !is_array($input) ||
                    array_is_list($input)
                ) {
                    return $this->response([
                        'message' => 'JSON invalido.',
                    ], 422);
                }

                $result = $this->service->save(
                    $this->firestore,
                    $uid,
                    $eventId,
                    $input
                );
            } else {
                $result = $this->service->show(
                    $this->firestore,
                    $uid,
                    $eventId
                );
            }

            $code = $result['code'];

            unset($result['code']);

            return $this->response(
                $result,
                $code
            );

        } catch (ValidationException $exception) {
            return $this->response([
                'message' => 'Configuracion invalida.',

                'errors' => $exception->errors(),
            ], 422);

        } catch (Throwable $exception) {
            Log::error(
                'Event access setup operation failed.',
                [
                    'exception' => get_class($exception),

                    'eventId' => $eventId,
                ]
            );

            return $this->response([
                'message' => 'No fue posible procesar la configuracion.',
            ], 500);
        }
    }

    private function response(
        array $data,
        int $status
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header(
                'Cache-Control',
                'private, no-store, max-age=0'
            )
            ->header(
                'X-Content-Type-Options',
                'nosniff'
            );
    }
}