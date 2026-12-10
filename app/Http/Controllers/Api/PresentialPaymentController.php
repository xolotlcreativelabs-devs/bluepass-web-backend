<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MultiTicketIssuanceService;
use App\Services\PresentialPaymentService;
use DomainException;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

class PresentialPaymentController extends Controller
{
    public function settings(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        PresentialPaymentService $service
    ): JsonResponse {
        return $this->execute(
            $request,
            'events',
            $eventId,
            $eventId,
            function () use (
                $request,
                $eventId,
                $firestore,
                $service
            ): array {
                $uid = $this->actor($request, 'seller');

                $this->validateRequest($request, false);

                return $service->settings(
                    $firestore,
                    $uid,
                    $eventId
                );
            }
        );
    }

    public function updateSettings(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        PresentialPaymentService $service
    ): JsonResponse {
        return $this->execute(
            $request,
            'events',
            $eventId,
            $eventId,
            function () use (
                $request,
                $eventId,
                $firestore,
                $service
            ): array {
                $uid = $this->actor($request, 'seller');

                $input = $this->validateRequest(
                    $request,
                    true
                );

                return $service->settings(
                    $firestore,
                    $uid,
                    $eventId,
                    $input
                );
            }
        );
    }

    public function updatePermission(
        Request $request,
        string $sellerId,
        FirestoreClient $firestore,
        PresentialPaymentService $service
    ): JsonResponse {
        return $this->execute(
            $request,
            'users',
            $sellerId,
            null,
            function () use (
                $request,
                $sellerId,
                $firestore,
                $service
            ): array {
                $adminId = $this->actor(
                    $request,
                    'admin'
                );

                $input = $this->validateRequest(
                    $request,
                    true
                );

                if (
                    count($input) !== 1 ||
                    !is_bool($input['allowed'] ?? null)
                ) {
                    throw new DomainException(
                        'El permiso debe ser booleano.',
                        422
                    );
                }

                return $service->setSellerPermission(
                    $firestore,
                    $adminId,
                    $sellerId,
                    $input['allowed']
                );
            }
        );
    }

    public function confirm(
        Request $request,
        string $eventId,
        string $orderId,
        PresentialPaymentService $service,
        MultiTicketIssuanceService $issuer
    ): JsonResponse {
        return $this->execute(
            $request,
            'orders',
            $orderId,
            $eventId,
            function () use (
                $request,
                $eventId,
                $orderId,
                $service,
                $issuer
            ): array {
                $uid = $this->actor($request, 'seller');

                $input = $this->validateRequest(
                    $request,
                    true
                );

                return $service->confirm(
                    $uid,
                    $eventId,
                    $orderId,
                    $input,
                    $issuer
                );
            }
        );
    }

    private function actor(
        Request $request,
        string $role
    ): string {
        $uid = $request->attributes->get('firebase_uid');

        if (!is_string($uid) || $uid === '') {
            throw new DomainException(
                'Debes iniciar sesion.',
                401
            );
        }

        if (
            $request->attributes->get('firebase_role') !== $role
        ) {
            throw new DomainException(
                'Usuario no autorizado.',
                403
            );
        }

        return $uid;
    }

    private function validateRequest(
        Request $request,
        bool $requiresBody
    ): array {
        if (
            $request->query() !== [] ||
            $request->allFiles() !== [] ||
            strlen($request->getContent()) > 4096
        ) {
            throw new DomainException(
                'Solicitud invalida.',
                422
            );
        }

        $content = trim($request->getContent());

        if (!$requiresBody) {
            if (
                $content !== '' &&
                !(
                    $request->isJson() &&
                    in_array($content, ['[]', '{}'], true)
                )
            ) {
                throw new DomainException(
                    'Solicitud invalida.',
                    422
                );
            }

            return [];
        }

        if (!$request->isJson()) {
            throw new DomainException(
                'Se requiere contenido JSON.',
                422
            );
        }

        try {
            $decoded = json_decode(
                $content,
                false,
                16,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new DomainException(
                'JSON invalido.',
                422
            );
        }

        if (!$decoded instanceof \stdClass) {
            throw new DomainException(
                'Solicitud invalida.',
                422
            );
        }

        return (array) $decoded;
    }

    private function execute(
        Request $request,
        string $resourceType,
        string $resourceId,
        ?string $eventId,
        callable $operation
    ): JsonResponse {
        try {
            PresentialPaymentService::ensureEnabled();

            return $this->respond(
                $operation(),
                200
            );
        } catch (DomainException $exception) {
            $status = $exception->getCode();

            return $this->respond(
                [
                    'message' => $exception->getMessage(),
                ],
                in_array(
                    $status,
                    [401, 403, 404, 409, 422, 503],
                    true
                ) ? $status : 409
            );
        } catch (AbortedException) {
            return $this->respond([
                'message' => 'Conflicto temporal. Reintenta el mismo cobro.',
            ], 503)->header('Retry-After', '1');
        } catch (InvalidArgumentException) {
            return $this->respond([
                'message' => 'Los datos del cobro no son validos.',
            ], 422);
        } catch (RuntimeException $exception) {
            if (
                $exception->getPrevious() instanceof AbortedException
            ) {
                return $this->respond([
                    'message' => 'Conflicto temporal. Reintenta el mismo cobro.',
                ], 503)->header('Retry-After', '1');
            }

            $this->recordPaymentError(
                $request,
                $resourceType,
                $resourceId,
                $eventId,
                $exception
            );

            Log::warning('No fue posible confirmar el cobro presencial', [
                'exception' => get_class($exception),
            ]);

            return $this->respond([
                'message' => 'El cobro no pudo confirmarse. Verifica el estado del pedido.',
            ], 409);
        } catch (Throwable $exception) {
            $this->recordPaymentError(
                $request,
                $resourceType,
                $resourceId,
                $eventId,
                $exception
            );

            Log::error('Error en el servicio de cobros presenciales', [
                'exception' => get_class($exception),
            ]);

            return $this->respond([
                'message' => 'No fue posible completar la operacion.',
            ], 500);
        }
    }

    private function recordPaymentError(
        Request $request,
        string $resourceType,
        string $resourceId,
        ?string $eventId,
        Throwable $exception
    ): void {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (
            !is_string($uid) ||
            !in_array($role, ['admin', 'seller'], true)
        ) {
            return;
        }

        try {
            $firestore = app(FirestoreClient::class);

            (new \App\Services\AuditErrorService())->record(
                $firestore,
                'payment_processing',
                $resourceType,
                $resourceId,
                $uid,
                $role,
                $exception,
                $eventId
            );
        } catch (Throwable $failure) {
            Log::warning(
                'No fue posible registrar auditoria de cobro',
                [
                    'exception' => get_class($failure),
                ]
            );
        }
    }

    private function respond(
        array $data,
        int $status
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header('Cache-Control', 'private, no-store');
    }
}