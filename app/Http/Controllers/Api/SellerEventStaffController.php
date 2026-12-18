<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SellerStaffManagementService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class SellerEventStaffController extends Controller
{
    public function store(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->execute($request, $id, null, 'created', $firestore);
    }

    public function revoke(
        Request $request,
        string $id,
        string $staffId,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->execute($request, $id, $staffId, 'revoked', $firestore);
    }

    public function reactivate(
        Request $request,
        string $id,
        string $staffId,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->execute($request, $id, $staffId, 'reactivated', $firestore);
    }

    private function execute(
        Request $request,
        string $eventId,
        ?string $staffId,
        string $action,
        FirestoreClient $firestore
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');

        if (!$this->validId($uid)) {
            return $this->respond(['message' => 'Debes iniciar sesion.'], 401);
        }

        if ($request->attributes->get('firebase_role') !== 'seller') {
            return $this->respond(['message' => 'Acceso denegado.'], 403);
        }

        if (!$this->validId($eventId)) {
            return $this->respond(['message' => 'Evento no encontrado.'], 404);
        }

        if ($request->query() !== [] || $request->files->count() > 0) {
            return $this->respond(['message' => 'Parametros no permitidos.'], 422);
        }

        try {
            $email = null;

            if ($action === 'created') {
                $input = $request->all();

                if (count($input) !== 1) {
                    return $this->respond(['message' => 'Indica correo o identificador.'], 422);
                }

                $event = $firestore->collection('events')
                    ->document($eventId)->snapshot();

                if (!$event->exists() ||
                    ($event->data()['sellerId'] ?? null) !== $uid
                ) {
                    return $this->respond(['message' => 'Evento no encontrado.'], 404);
                }

                if (array_key_exists('staffEmail', $input)) {
                    if (!is_string($input['staffEmail']) ||
                        strlen($input['staffEmail']) > 254 ||
                        !filter_var(trim($input['staffEmail']), FILTER_VALIDATE_EMAIL)
                    ) {
                        return $this->respond(['message' => 'Correo no valido.'], 422);
                    }

                    $email = trim($input['staffEmail']);

                    $matches = $firestore->collection('users')
                        ->where('email', '=', $email)
                        ->limit(2)->documents();

                    $ids = [];

                    foreach ($matches as $document) {
                        if ($document->exists()) {
                            $ids[] = $document->id();
                        }
                    }

                    if (count($ids) !== 1) {
                        return $this->respond(['message' => 'Personal no disponible.'], 404);
                    }

                    $staffId = $ids[0];
                } else {
                    $staffId = $input['staffId'] ?? null;
                }

            } elseif ($request->all() !== []) {
                return $this->respond(['message' => 'Parametros no permitidos.'], 422);
            }

            if (!$this->validId($staffId)) {
                return $this->respond(['message' => 'Identificador no valido.'], 422);
            }

            $result = app(SellerStaffManagementService::class)->change(
                $firestore, $uid, $eventId, $staffId, $action, $email
            );

            $code = $result['code'];
            unset($result['code']);

            return $this->respond($result, $code);

        } catch (Throwable $exception) {
            Log::error('Error al gestionar equipo del vendedor', [
                'exception' => get_class($exception),
            ]);

            return $this->respond([
                'message' => 'No fue posible actualizar la asignacion.',
            ], 500);
        }
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) &&
            preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) === 1;
    }

    private function respond(array $data, int $status): JsonResponse
    {
        return response()->json($data, $status)
            ->header('Cache-Control', 'private, no-store');
    }
}