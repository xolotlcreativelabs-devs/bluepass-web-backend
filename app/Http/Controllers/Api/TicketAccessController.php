<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TicketAccessService;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;
use OverflowException;
use Throwable;

class TicketAccessController extends Controller
{
    /**
     * Validar el codigo QR de una entrada.
     */
    public function validateQr(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        TicketAccessService $service
    ): JsonResponse {
        if ($error = $this->authorizeStaff($request)) {
            return $error;
        }

        if (
            !$request->isJson() ||
            $request->query() !== [] ||
            $request->allFiles() !== [] ||
            strlen($request->getContent()) > 2048
        ) {
            return $this->error(
                422,
                'INVALID_REQUEST',
                'Debes proporcionar el codigo QR en formato JSON.'
            );
        }

        try {
            $input = json_decode(
                $request->getContent(),
                true,
                16,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            return $this->error(
                422,
                'INVALID_REQUEST',
                'El contenido JSON no es valido.'
            );
        }

        if (
            !is_array($input) ||
            array_keys($input) !== ['qrValue'] ||
            !is_string($input['qrValue'])
        ) {
            return $this->error(
                422,
                'INVALID_REQUEST',
                'Debes proporcionar unicamente el campo qrValue.'
            );
        }

        try {
            $result = $service->validate(
                $firestore,
                $request->attributes->get('firebase_uid'),
                $eventId,
                $input['qrValue']
            );

            return $this->serviceResponse($result);
        } catch (AbortedException $exception) {
            return $this->error(
                503,
                'TEMPORARY_CONFLICT',
                'No fue posible confirmar el acceso. Consulta nuevamente.'
            )->header('Retry-After', '1');
        } catch (Throwable $exception) {
            (new \App\Services\AuditErrorService())->record(
                $firestore,
                'qr_validation',
                'events',
                $eventId,
                $request->attributes->get('firebase_uid'),
                $request->attributes->get('firebase_role'),
                $exception,
                $eventId
            );

            return $this->failure($exception);
        }
    }

    /**
     * Consultar los indicadores de acceso.
     */
    public function counts(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        TicketAccessService $service
    ): JsonResponse {
        if ($error = $this->authorizeStaff($request)) {
            return $error;
        }

        $raw = trim($request->getContent());

        if (
            $request->all() !== [] ||
            $request->allFiles() !== [] ||
            (
                $raw !== '' &&
                !(
                    $request->isJson() &&
                    in_array($raw, ['[]', '{}'], true)
                )
            )
        ) {
            return $this->error(
                422,
                'INVALID_REQUEST',
                'No se permiten parametros adicionales.'
            );
        }

        try {
            $result = $service->counts(
                $firestore,
                $request->attributes->get('firebase_uid'),
                $eventId
            );

            return $this->serviceResponse($result);
        } catch (AbortedException | OverflowException $exception) {
            return $this->error(
                503,
                'COUNTS_UNAVAILABLE',
                'Los conteos no estan disponibles temporalmente.'
            );
        } catch (Throwable $exception) {
            (new \App\Services\AuditErrorService())->record(
                $firestore,
                'access_counts',
                'events',
                $eventId,
                $request->attributes->get('firebase_uid'),
                $request->attributes->get('firebase_role'),
                $exception,
                $eventId
            );

            return $this->failure($exception);
        }
    }

    private function authorizeStaff(
        Request $request
    ): ?JsonResponse {
        $uid = $request->attributes->get('firebase_uid');

        if (
            !is_string($uid) ||
            preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $uid) !== 1
        ) {
            return $this->error(
                401,
                'AUTHENTICATION_REQUIRED',
                'Debes iniciar sesion.'
            );
        }

        if ($request->attributes->get('firebase_role') !== 'staff') {
            return $this->error(
                403,
                'STAFF_NOT_AUTHORIZED',
                'No tienes permisos para validar entradas.'
            );
        }

        return null;
    }

    private function serviceResponse(array $result): JsonResponse
    {
        $code = $result['code'];

        unset($result['code']);

        return $this->respond($result, $code);
    }

    private function failure(Throwable $exception): JsonResponse
    {
        Log::error(
            'Error al procesar accesos BluePass',
            ['exception' => get_class($exception)]
        );

        return $this->error(
            500,
            'SERVER_ERROR',
            'No fue posible confirmar la operacion.'
        );
    }

    private function error(
        int $status,
        string $reason,
        string $message
    ): JsonResponse {
        return $this->respond([
            'accepted' => false,
            'reason' => $reason,
            'message' => $message,
        ], $status);
    }

    private function respond(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header(
                'Cache-Control',
                'private, no-store, no-cache, max-age=0'
            )
            ->header('Pragma', 'no-cache')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
