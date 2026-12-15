<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TicketAccessService;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use OverflowException;
use Throwable;

final class StaffScanHistoryController extends Controller
{
    public function index(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        TicketAccessService $service
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');

        if (
            !is_string($uid) ||
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $uid
            ) !== 1
        ) {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if (
            $request->attributes->get('firebase_role')
                !== 'staff'
        ) {
            return $this->respond([
                'message' => 'No tienes permisos.',
            ], 403);
        }

        // Permitir peticiones GET sin cuerpo o con JSON vacio.
        $raw = trim($request->getContent());

        $hasInvalidBody =
            $raw !== '' &&
            !(
                $request->isJson() &&
                in_array($raw, ['[]', '{}'], true)
            );

        if (
            array_diff(
                array_keys($request->query()),
                ['limit', 'cursor']
            ) !== [] ||
            $request->allFiles() !== [] ||
            $request->request->all() !== [] ||
            $request->json()->all() !== [] ||
            $hasInvalidBody
        ) {
            return $this->respond([
                'reason' => 'INVALID_REQUEST',
                'message' => 'Parametros no permitidos.',
            ], 422);
        }

        $validator = Validator::make(
            $request->query(),
            [
                'limit' => [
                    'sometimes',
                    'required',
                    'integer',
                    'min:1',
                    'max:100',
                ],
                'cursor' => [
                    'sometimes',
                    'required',
                    'string',
                    'regex:/\A[A-Za-z0-9_-]{1,1024}\z/',
                ],
            ]
        );

        if ($validator->fails()) {
            return $this->respond([
                'reason' => 'INVALID_REQUEST',
                'message' => 'Parametros de consulta invalidos.',
            ], 422);
        }

        $input = $validator->validated();

        try {
            $result = $service->scanHistory(
                $firestore,
                $uid,
                $eventId,
                (int) ($input['limit'] ?? 20),
                $input['cursor'] ?? null
            );

            $status = $result['code'];

            unset($result['code']);

            return $this->respond($result, $status);

        } catch (InvalidArgumentException $exception) {
            return $this->respond([
                'reason' => 'INVALID_REQUEST',
                'message' => 'Parametros de historial invalidos.',
            ], 422);

        } catch (AbortedException | OverflowException $exception) {
            return $this->respond([
                'reason' => 'HISTORY_UNAVAILABLE',
                'message' =>
                    'El historial no esta disponible temporalmente.',
            ], 503);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar historial de escaneos',
                [
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'reason' => 'SERVER_ERROR',
                'message' =>
                    'No fue posible consultar el historial.',
            ], 500);
        }
    }

    private function respond(
        array $data,
        int $status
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