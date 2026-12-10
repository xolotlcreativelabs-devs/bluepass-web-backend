<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PresentialClaimCodeService;
use App\Services\PresentialPurchaseClaimService;
use App\Services\PresentialSalesEnvironment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class PresentialPurchaseClaimController extends Controller
{
    public function store(
        Request $request,
        PresentialPurchaseClaimService $service
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!is_string($uid) || $uid === '') {
            return $this->respond(
                ['message' => 'Debes iniciar sesion.'],
                401
            );
        }

        if ($role !== 'customer') {
            return $this->respond(
                ['message' => 'Usuario no autorizado.'],
                403
            );
        }

        if (!PresentialSalesEnvironment::purchaseRecoveryEnabled()) {
            return $this->respond(
                ['message' => 'La vinculacion aun no esta habilitada.'],
                503
            );
        }

        if (
            !$request->isJson() ||
            $request->query() !== [] ||
            $request->allFiles() !== [] ||
            strlen($request->getContent()) > 1024
        ) {
            return $this->respond(
                ['message' => 'Solicitud invalida.'],
                422
            );
        }

        $input = $request->all();

        if (
            array_diff(
                array_keys($input),
                ['orderId', 'claimCode']
            ) !== [] ||
            count($input) !== 2
        ) {
            return $this->respond(
                ['message' => 'Datos de vinculacion invalidos.'],
                422
            );
        }

        $orderId = $input['orderId'] ?? null;
        $code = $input['claimCode'] ?? null;

        if (
            !is_string($orderId) ||
            preg_match('/\A[a-f0-9]{64}\z/', $orderId) !== 1 ||
            (new PresentialClaimCodeService())->normalize($code) === null
        ) {
            return $this->respond(
                ['message' => 'Datos de vinculacion invalidos.'],
                422
            );
        }

        try {
            $count = $service->claimAnonymous(
                $uid,
                $orderId,
                $code
            );

            if ($count === 0) {
                return $this->respond([
                    'message' =>
                        'No fue posible vincular la compra con estos datos.',
                ], 404);
            }

            return $this->respond([
                'message' => 'Compra vinculada correctamente.',
                'orderId' => $orderId,
                'claimedTickets' => $count,
            ], 200);
        } catch (Throwable $exception) {
            Log::error(
                'Error al vincular compra presencial',
                ['exception' => get_class($exception)]
            );

            return $this->respond([
                'message' => 'No fue posible completar la vinculacion.',
            ], 503);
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
