<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SeatMapTemplateService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class SellerSeatMapTemplateController extends Controller
{
    public function __construct(
        private FirestoreClient $firestore,
        private SeatMapTemplateService $service,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        return $this->handle($request, 'index');
    }

    public function store(Request $request): JsonResponse
    {
        return $this->handle($request, 'store');
    }

    public function show(
        Request $request,
        string $id
    ): JsonResponse {
        return $this->handle($request, 'show', $id);
    }

    public function update(
        Request $request,
        string $id
    ): JsonResponse {
        return $this->handle($request, 'update', $id);
    }

    public function destroy(
        Request $request,
        string $id
    ): JsonResponse {
        return $this->handle($request, 'delete', $id);
    }

    public function duplicate(
        Request $request,
        string $id
    ): JsonResponse {
        return $this->handle($request, 'duplicate', $id);
    }

    public function apply(
        Request $request,
        string $eventId
    ): JsonResponse {
        return $this->handle($request, 'apply', $eventId);
    }

    private function respond(
        array $data,
        int $code
    ): JsonResponse {
        return response()
            ->json($data, $code)
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    private function handle(
        Request $request,
        string $action,
        ?string $id = null
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');

        if (
            !is_string($uid) ||
            !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $uid)
        ) {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if (
            $request->attributes->get('firebase_role')
                !== 'seller'
        ) {
            return $this->respond([
                'message' => 'No tienes permisos.',
            ], 403);
        }

        if (
            $id !== null &&
            !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id)
        ) {
            return $this->respond([
                'message' => 'Recurso inexistente.',
            ], 404);
        }

        if (
            $request->query() !== [] ||
            $request->files->count() > 0
        ) {
            return $this->respond([
                'message' => 'Parametros no permitidos.',
            ], 422);
        }

        $write = !in_array(
            $action,
            ['index', 'show'],
            true
        );

        if ($write && !$request->isJson()) {
            return $this->respond([
                'message' => 'Se requiere una solicitud JSON.',
            ], 415);
        }

        if (!$write && $request->all() !== []) {
            return $this->respond([
                'message' => 'Parametros no permitidos.',
            ], 422);
        }

        if (strlen($request->getContent()) > 250000) {
            return $this->respond([
                'message' => 'Solicitud demasiado grande.',
            ], 413);
        }

        try {
            $input = $request->json()->all();

            $result = match ($action) {
                'index' => $this->service->index(
                    $this->firestore,
                    $uid
                ),

                'show' => $this->service->show(
                    $this->firestore,
                    $uid,
                    $id
                ),

                'store' => $this->service->save(
                    $this->firestore,
                    $uid,
                    $input
                ),

                'update' => $this->service->save(
                    $this->firestore,
                    $uid,
                    $input,
                    $id
                ),

                'delete' => $this->service->delete(
                    $this->firestore,
                    $uid,
                    $id,
                    $input
                ),

                'duplicate' => $this->service->duplicate(
                    $this->firestore,
                    $uid,
                    $id,
                    $input
                ),

                'apply' => $this->service->apply(
                    $this->firestore,
                    $uid,
                    $id,
                    $input
                ),
            };

            $code = $result['code'];

            unset($result['code']);

            return $this->respond($result, $code);

        } catch (ValidationException $exception) {
            return $this->respond([
                'message' => 'El diseno contiene datos invalidos.',
                'errors' => $exception->errors(),
            ], 422);

        } catch (Throwable $exception) {
            Log::error(
                'Error en biblioteca de croquis BluePass',
                [
                    'action' => $action,
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' => 'No fue posible gestionar el diseno.',
            ], 500);
        }
    }
}