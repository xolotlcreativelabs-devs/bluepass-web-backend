<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AccessReportService;
use App\Services\ReportFilterService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use OutOfBoundsException;
use OverflowException;
use Throwable;

class AccessReportController extends Controller
{
    /**
     * Consultar los indicadores generales de acceso.
     */
    public function adminAccess(
        Request $request,
        FirestoreClient $firestore,
        AccessReportService $reports
    ): JsonResponse {
        return $this->generate(
            $request,
            $firestore,
            $reports,
            'admin'
        );
    }

    /**
     * Consultar los accesos de eventos propios.
     */
    public function sellerAccess(
        Request $request,
        FirestoreClient $firestore,
        AccessReportService $reports
    ): JsonResponse {
        return $this->generate(
            $request,
            $firestore,
            $reports,
            'seller'
        );
    }

    /**
     * Validar permisos y generar el reporte.
     */
    private function generate(
        Request $request,
        FirestoreClient $firestore,
        AccessReportService $reports,
        string $requiredRole
    ): JsonResponse {
        $uid = $request->attributes->get(
            'firebase_uid'
        );

        $role = $request->attributes->get(
            'firebase_role'
        );

        if (!is_string($uid) || $uid === '') {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if ($role !== $requiredRole) {
            return $this->respond([
                'message' =>
                    'No tienes permisos para consultar los accesos.',
            ], 403);
        }

        $filterService = new ReportFilterService();

        try {
            $filters = $filterService->validate(
                $request,
                [],
                true,
                10000
            );

        } catch (InvalidArgumentException $exception) {
            return $this->respond([
                'message' =>
                    'Los parametros de consulta no son validos.',
                'detail' => $exception->getMessage(),
            ], 422);
        }

        // El alcance proviene de la identidad autenticada.
        $sellerId = $requiredRole === 'seller'
            ? $uid
            : null;

        try {
            // Mantener compatibilidad con consultas anteriores.
            if (
                $filters['eventId'] === null &&
                !$filterService->hasPeriod($filters)
            ) {
                $report = $reports->generate(
                    $firestore,
                    $sellerId,
                    $filters['page'],
                    $filters['limit']
                );
            } else {
                $report = $reports->generate(
                    $firestore,
                    $sellerId,
                    $filters['page'],
                    $filters['limit'],
                    $filters
                );
            }

            return $this->respond([
                'message' =>
                    'Indicadores de acceso consultados correctamente.',
                'report' => $report,
            ], 200);

        } catch (OutOfBoundsException $exception) {
            return $this->respond([
                'message' => 'El evento no existe.',
            ], 404);

        } catch (OverflowException $exception) {
            Log::warning(
                'Limite de consulta de accesos BluePass',
                [
                    'exception' => get_class($exception),
                    'scope' => $requiredRole,
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible generar el reporte completo dentro de los limites permitidos.',
            ], 503);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar accesos BluePass',
                [
                    'exception' => get_class($exception),
                    'scope' => $requiredRole,
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible consultar los indicadores de acceso.',
            ], 500);
        }
    }

    /**
     * Evitar almacenamiento en cache de datos privados.
     */
    private function respond(
        array $data,
        int $status
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header(
                'Cache-Control',
                'private, no-store'
            );
    }
}