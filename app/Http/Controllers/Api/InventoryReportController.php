<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\InventoryReportService;
use App\Services\ReportFilterService;
use DomainException;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use OutOfBoundsException;
use OverflowException;
use Throwable;

class InventoryReportController extends Controller
{
    /**
     * Consultar el inventario general.
     */
    public function adminInventory(
        Request $request,
        FirestoreClient $firestore,
        InventoryReportService $reports
    ): JsonResponse {
        return $this->generate(
            $request,
            $firestore,
            $reports,
            'admin'
        );
    }

    /**
     * Consultar el inventario propio del vendedor.
     */
    public function sellerInventory(
        Request $request,
        FirestoreClient $firestore,
        InventoryReportService $reports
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
        InventoryReportService $reports,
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
                    'No tienes permisos para consultar este inventario.',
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

        // Obtener el alcance desde la identidad autenticada.
        $sellerId = $requiredRole === 'seller'
            ? $uid
            : null;

        try {
            // Mantener compatibilidad con consultas sin filtros.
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
                    'Inventario consultado correctamente.',
                'report' => $report,
            ], 200);

        } catch (OutOfBoundsException $exception) {
            return $this->respond([
                'message' => 'El evento no existe.',
            ], 404);

        } catch (DomainException $exception) {
            Log::warning(
                'Inventario inconsistente en reporte BluePass',
                [
                    'exception' => get_class($exception),
                    'scope' => $requiredRole,
                ]
            );

            return $this->respond([
                'message' =>
                    'El inventario contiene datos inconsistentes.',
                'code' => 'INCONSISTENT_INVENTORY',
            ], 409);

        } catch (OverflowException $exception) {
            Log::warning(
                'Limite de consulta de inventario BluePass',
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
                'Error al consultar inventario BluePass',
                [
                    'exception' => get_class($exception),
                    'scope' => $requiredRole,
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible consultar el inventario.',
            ], 500);
        }
    }

    /**
     * Proteger las respuestas privadas contra cache.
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