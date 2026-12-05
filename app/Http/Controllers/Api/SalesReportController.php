<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReportFilterService;
use App\Services\SalesReportService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use OutOfBoundsException;
use OverflowException;
use Throwable;

class SalesReportController extends Controller
{
    /**
     * Consultar todos los pedidos como administrador.
     */
    public function adminOrders(
        Request $request,
        FirestoreClient $firestore,
        SalesReportService $reports
    ): JsonResponse {
        return $this->generate(
            $request,
            $firestore,
            $reports,
            'admin',
            'orders'
        );
    }

    /**
     * Consultar todos los pagos como administrador.
     */
    public function adminPayments(
        Request $request,
        FirestoreClient $firestore,
        SalesReportService $reports
    ): JsonResponse {
        return $this->generate(
            $request,
            $firestore,
            $reports,
            'admin',
            'payments'
        );
    }

    /**
     * Consultar los pedidos propios del vendedor.
     */
    public function sellerOrders(
        Request $request,
        FirestoreClient $firestore,
        SalesReportService $reports
    ): JsonResponse {
        return $this->generate(
            $request,
            $firestore,
            $reports,
            'seller',
            'orders'
        );
    }

    /**
     * Consultar los pagos propios del vendedor.
     */
    public function sellerPayments(
        Request $request,
        FirestoreClient $firestore,
        SalesReportService $reports
    ): JsonResponse {
        return $this->generate(
            $request,
            $firestore,
            $reports,
            'seller',
            'payments'
        );
    }

    /**
     * Validar el acceso y generar el reporte.
     */
    private function generate(
        Request $request,
        FirestoreClient $firestore,
        SalesReportService $reports,
        string $requiredRole,
        string $type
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
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        // Comprobar el rol requerido.
        if ($role !== $requiredRole) {
            return $this->respond([
                'message' =>
                    'No tienes permisos para consultar este reporte.',
            ], 403);
        }

        $states = $type === 'orders'
            ? [
                'pending',
                'paid',
                'cancelled',
                'expired',
                'unknown',
            ]
            : [
                'confirmed',
                'pending',
                'cancelled',
                'expired',
                'inconsistent',
                'unknown',
            ];

        $filterService = new ReportFilterService();

        // Validar los filtros mediante el servicio compartido.
        try {
            $filters = $filterService->validate(
                $request,
                $states,
                true,
                1000
            );

        } catch (InvalidArgumentException $exception) {
            return $this->respond([
                'message' =>
                    'Los parametros de consulta no son validos.',
                'detail' => $exception->getMessage(),
            ], 422);
        }

        // El alcance proviene exclusivamente del middleware.
        $sellerId = $requiredRole === 'seller'
            ? $uid
            : null;

        try {
            $report = $type === 'orders'
                ? $reports->orders(
                    $firestore,
                    $sellerId,
                    $filters['status'],
                    $filters['page'],
                    $filters['limit'],
                    $filters
                )
                : $reports->payments(
                    $firestore,
                    $sellerId,
                    $filters['status'],
                    $filters['page'],
                    $filters['limit'],
                    $filters
                );

            return $this->respond([
                'message' =>
                    'Reporte consultado correctamente.',
                'report' => $report,
            ], 200);

        } catch (OutOfBoundsException $exception) {
            // No revelar si el evento pertenece a otro vendedor.
            return $this->respond([
                'message' => 'El evento no existe.',
            ], 404);

        } catch (OverflowException $exception) {
            Log::warning(
                'Limite de consulta de reportes BluePass',
                [
                    'exception' => get_class($exception),
                    'type' => $type,
                    'scope' => $requiredRole,
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible generar el reporte completo dentro de los limites permitidos.',
            ], 503);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar reportes de ventas BluePass',
                [
                    'exception' => get_class($exception),
                    'type' => $type,
                    'scope' => $requiredRole,
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible consultar el reporte.',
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