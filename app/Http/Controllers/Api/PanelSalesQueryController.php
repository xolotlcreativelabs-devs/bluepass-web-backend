<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PanelSalesQueryService;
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

class PanelSalesQueryController extends Controller
{
    public function tickets(
        Request $request,
        FirestoreClient $firestore,
        PanelSalesQueryService $service,
        ReportFilterService $filters
    ): JsonResponse {
        return $this->execute(
            $request,
            function (?string $sellerId) use (
                $request,
                $firestore,
                $service,
                $filters
            ): array {
                $validated = $filters->validate(
                    $request,
                    PanelSalesQueryService::TICKET_STATUSES,
                    true,
                    1000
                );

                return [
                    'report' => $service->tickets(
                        $firestore,
                        $sellerId,
                        $validated
                    ),
                ];
            }
        );
    }

    public function ticket(
        Request $request,
        string $ticketId,
        FirestoreClient $firestore,
        PanelSalesQueryService $service
    ): JsonResponse {
        return $this->execute(
            $request,
            function (?string $sellerId) use (
                $request,
                $firestore,
                $service,
                $ticketId
            ): array {
                $this->requireEmptyRequest($request);

                return [
                    'ticket' => $service->ticket(
                        $firestore,
                        $sellerId,
                        $ticketId
                    ),
                ];
            }
        );
    }

    public function order(
        Request $request,
        string $orderId,
        FirestoreClient $firestore,
        PanelSalesQueryService $service
    ): JsonResponse {
        return $this->execute(
            $request,
            function (?string $sellerId) use (
                $request,
                $firestore,
                $service,
                $orderId
            ): array {
                $this->requireEmptyRequest($request);

                return $service->order(
                    $firestore,
                    $sellerId,
                    $orderId
                );
            }
        );
    }

    public function receipt(
        Request $request,
        string $orderId,
        FirestoreClient $firestore,
        PanelSalesQueryService $service
    ): JsonResponse {
        return $this->execute(
            $request,
            function (?string $sellerId) use (
                $request,
                $firestore,
                $service,
                $orderId
            ): array {
                $this->requireEmptyRequest($request);

                return [
                    'receipt' => $service->receipt(
                        $firestore,
                        $sellerId,
                        $orderId
                    ),
                ];
            }
        );
    }

    private function execute(
        Request $request,
        callable $operation
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!is_string($uid) || $uid === '') {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        $requiredRole = $request->is('api/admin/*')
            ? 'admin'
            : 'seller';

        if ($role !== $requiredRole) {
            return $this->respond([
                'message' => 'No tienes permisos.',
            ], 403);
        }

        try {
            $sellerId = $role === 'seller'
                ? $uid
                : null;

            return $this->respond(
                array_merge(
                    [
                        'message' =>
                            'Consulta realizada correctamente.',
                    ],
                    $operation($sellerId)
                )
            );

        } catch (InvalidArgumentException $exception) {
            return $this->respond([
                'message' =>
                    'Los parametros de consulta no son validos.',
            ], 422);

        } catch (OutOfBoundsException $exception) {
            return $this->respond([
                'message' =>
                    'El recurso solicitado no existe.',
            ], 404);

        } catch (DomainException $exception) {
            return $this->respond([
                'message' => $exception->getMessage(),
            ], 409);

        } catch (OverflowException $exception) {
            return $this->respond([
                'message' =>
                    'La consulta supera los limites permitidos.',
            ], 503);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar ventas y boletos de paneles',
                [
                    'exception' => get_class($exception),
                    'scope' => $requiredRole,
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible completar la consulta.',
            ], 500);
        }
    }

    private function requireEmptyRequest(
        Request $request
    ): void {
        if (
            $request->query() !== [] ||
            $request->request->all() !== [] ||
            $request->allFiles() !== []
        ) {
            throw new InvalidArgumentException();
        }

        $content = trim($request->getContent());

        if ($content === '') {
            return;
        }

        if (!$request->isJson()) {
            throw new InvalidArgumentException();
        }

        $decoded = json_decode($content, true);

        if (
            json_last_error() !== JSON_ERROR_NONE ||
            !is_array($decoded) ||
            $decoded !== []
        ) {
            throw new InvalidArgumentException();
        }
    }

    private function respond(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header('Cache-Control', 'private, no-store')
            ->header('Pragma', 'no-cache')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}