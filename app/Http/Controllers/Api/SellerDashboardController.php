<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DashboardReportService;
use App\Services\ReportFilterService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use OutOfBoundsException;
use OverflowException;
use Throwable;

class SellerDashboardController extends Controller
{
    /**
     * Consultar los indicadores propios del vendedor.
     */
    public function index(
        Request $request,
        FirestoreClient $firestore,
        DashboardReportService $reports
    ): JsonResponse {
        $uid = $request->attributes->get(
            'firebase_uid'
        );

        $role = $request->attributes->get(
            'firebase_role'
        );

        // Verificar la identidad autenticada.
        if (!is_string($uid) || $uid === '') {
            return $this->respond([
                'message' =>
                    'No fue posible verificar la identidad.',
            ], 401);
        }

        // Permitir exclusivamente vendedores.
        if ($role !== 'seller') {
            return $this->respond([
                'message' =>
                    'No tienes permisos para consultar los indicadores del vendedor.',
            ], 403);
        }

        $filterService = new ReportFilterService();

        try {
            // Validar filtros sin permitir cambiar el propietario.
            $filters = $filterService->validate(
                $request,
                [],
                false
            );

        } catch (InvalidArgumentException $exception) {
            return $this->respond([
                'message' =>
                    'La consulta contiene parametros no permitidos.',
                'detail' => $exception->getMessage(),
            ], 422);
        }

        try {
            // Mantener compatibilidad con consultas anteriores.
            if (
                $filters['eventId'] === null &&
                !$filterService->hasPeriod($filters)
            ) {
                $dashboard = $reports->sellerSummary(
                    $firestore,
                    $uid
                );
            } else {
                $dashboard = $reports->sellerSummary(
                    $firestore,
                    $uid,
                    $filters
                );
            }

            return $this->respond([
                'message' =>
                    'Indicadores del vendedor consultados correctamente.',
                'dashboard' => $dashboard,
            ], 200);

        } catch (OutOfBoundsException $exception) {
            // No revelar la existencia de eventos ajenos.
            return $this->respond([
                'message' => 'El evento no existe.',
            ], 404);

        } catch (OverflowException $exception) {
            Log::warning(
                'Limite de consulta de indicadores del vendedor',
                [
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible generar el reporte completo dentro de los limites permitidos.',
            ], 503);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar indicadores del vendedor BluePass',
                [
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible consultar los indicadores del vendedor.',
            ], 500);
        }
    }

    /**
     * Evitar almacenamiento en cache de reportes privados.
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