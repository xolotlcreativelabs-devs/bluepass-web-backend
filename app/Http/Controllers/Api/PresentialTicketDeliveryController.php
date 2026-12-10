<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PresentialTicketDeliveryService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class PresentialTicketDeliveryController extends Controller
{
    public function download(
        Request $request,
        string $eventId,
        string $orderId,
        PresentialTicketDeliveryService $service
    ): Response {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!is_string($uid) || $uid === '') {
            return $this->error(
                'Debes iniciar sesion.',
                401
            );
        }

        if ($role !== 'seller') {
            return $this->error(
                'Usuario no autorizado.',
                403
            );
        }

        if (
            array_diff(
                array_keys($request->query()),
                ['includeClaimCode']
            ) !== [] ||
            array_diff(
                array_keys($request->all()),
                ['includeClaimCode']
            ) !== [] ||
            (
                $request->query('includeClaimCode') !== null &&
                $request->query('includeClaimCode') !== '1'
            ) ||
            $request->allFiles() !== [] ||
            trim($request->getContent()) !== ''
        ) {
            return $this->error(
                'La solicitud contiene datos no permitidos.',
                422
            );
        }

        try {
            $pdf = $service->download(
                $uid,
                $eventId,
                $orderId,
                $request->query('includeClaimCode') === '1'
            );

            return response($pdf, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' =>
                    'attachment; filename="BluePass-' .
                    $orderId . '.pdf"',
                'Cache-Control' =>
                    'private, no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'no-referrer',
            ]);
        } catch (DomainException $exception) {
            $status = $exception->getCode();

            return $this->error(
                $exception->getMessage(),
                in_array(
                    $status,
                    [401, 403, 404, 409, 422, 503],
                    true
                ) ? $status : 409
            );
        } catch (Throwable $exception) {
            Log::error(
                'Error al generar boletos presenciales',
                ['exception' => get_class($exception)]
            );

            return $this->error(
                'No fue posible generar los boletos.',
                500
            );
        }
    }

    private function error(
        string $message,
        int $status
    ): Response {
        return response()->json([
            'message' => $message,
        ], $status)->header(
            'Cache-Control',
            'private, no-store'
        );
    }
}
