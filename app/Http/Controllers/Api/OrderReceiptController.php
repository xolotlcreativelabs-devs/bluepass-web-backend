<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OrderReceiptService;
use DomainException;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class OrderReceiptController extends Controller
{
    public function show(
        Request $request,
        string $orderId,
        FirestoreClient $firestore
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!is_string($uid) || $uid === '') {
            return $this->respond([
                'message' =>
                    'Debes iniciar sesion para consultar comprobantes.',
            ], 401);
        }

        if ($role !== 'customer') {
            return $this->respond([
                'message' =>
                    'Solo los compradores pueden consultar comprobantes.',
            ], 403);
        }

        if (
            preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $orderId
            ) !== 1
        ) {
            return $this->notFound();
        }

        if ($request->query() !== []) {
            return $this->respond([
                'message' =>
                    'La consulta contiene parametros no permitidos.',
            ], 422);
        }

        try {
            $document = $firestore
                ->collection('orders')
                ->document($orderId)
                ->snapshot();

            if (!$document->exists()) {
                return $this->notFound();
            }

            $order = $document->data();

            if (
                !is_array($order) ||
                ($order['userId'] ?? null) !== $uid
            ) {
                return $this->notFound();
            }

            $receipt = app(OrderReceiptService::class)
                ->build(
                    $orderId,
                    $order,
                    $request->attributes->get('firebase_verified_email')
                );

            return $this->respond([
                'message' =>
                    'Comprobante consultado correctamente.',
                'receipt' => $receipt,
            ]);

        } catch (DomainException $exception) {
            return $this->respond([
                'message' => $exception->getMessage(),
            ], 409);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar comprobante BluePass',
                [
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible consultar el comprobante.',
            ], 500);
        }
    }

    private function notFound(): JsonResponse
    {
        return $this->respond([
            'message' => 'El pedido no existe.',
        ], 404);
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