<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RefundService;
use DomainException;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class RefundController extends Controller
{
    public function __construct(
        private RefundService $refunds,
        private FirestoreClient $firestore
    ) {
    }

    public function eligibility(
        Request $request,
        string $orderId
    ): JsonResponse {
        return $this->execute(
            $request,
            'customer',
            function (string $uid) use (
                $request,
                $orderId
            ): array {
                $this->validateEmpty($request);

                return $this->refunds->eligibility(
                    $this->firestore,
                    $uid,
                    $orderId
                );
            }
        );
    }

    public function store(
        Request $request,
        string $orderId
    ): JsonResponse {
        return $this->execute(
            $request,
            'customer',
            function (string $uid) use (
                $request,
                $orderId
            ): array {
                $input = $this->validateBody(
                    $request,
                    [
                        'reason' => [
                            'required',
                            'string',
                            'min:10',
                            'max:2000',
                        ],
                    ]
                );

                return $this->refunds->create(
                    $this->firestore,
                    $uid,
                    $orderId,
                    $input['reason']
                );
            }
        );
    }

    public function index(
        Request $request
    ): JsonResponse {
        return $this->listFor(
            $request,
            'customer'
        );
    }

    public function show(
        Request $request,
        string $id
    ): JsonResponse {
        return $this->showFor(
            $request,
            'customer',
            $id
        );
    }

    public function adminIndex(
        Request $request
    ): JsonResponse {
        return $this->listFor(
            $request,
            'admin'
        );
    }

    public function adminShow(
        Request $request,
        string $id
    ): JsonResponse {
        return $this->showFor(
            $request,
            'admin',
            $id
        );
    }

    public function updateStatus(
        Request $request,
        string $id
    ): JsonResponse {
        return $this->execute(
            $request,
            'admin',
            function (string $uid) use (
                $request,
                $id
            ): array {
                $input = $this->validateBody(
                    $request,
                    [
                        'status' => [
                            'required',
                            'string',
                            'in:approved,rejected',
                        ],
                        'reason' => [
                            'required',
                            'string',
                            'min:10',
                            'max:2000',
                        ],
                    ]
                );

                return $this->refunds->decide(
                    $this->firestore,
                    $uid,
                    $id,
                    $input['status'],
                    $input['reason']
                );
            }
        );
    }

    private function listFor(
        Request $request,
        string $role
    ): JsonResponse {
        return $this->execute(
            $request,
            $role,
            function (string $uid) use (
                $request,
                $role
            ): array {
                $query = $request->query();

                if (
                    array_diff(
                        array_keys($query),
                        ['limit', 'cursor']
                    ) !== [] ||
                    $request->files->count() > 0 ||
                    $request->json()->all() !== [] ||
                    $request->request->all() !== []
                ) {
                    throw new DomainException(
                        'Parametros no permitidos.',
                        422
                    );
                }

                $validator = Validator::make(
                    $query,
                    [
                        'limit' => [
                            'sometimes',
                            'required',
                            'integer',
                            'min:1',
                            'max:50',
                        ],
                        'cursor' => [
                            'sometimes',
                            'required',
                            'string',
                            'regex:/\A[A-Za-z0-9_-]{1,128}\z/',
                        ],
                    ]
                );

                if ($validator->fails()) {
                    throw new DomainException(
                        'Parametros de consulta invalidos.',
                        422
                    );
                }

                $data = $validator->validated();

                return $this->refunds->listing(
                    $this->firestore,
                    $uid,
                    $role,
                    (int) ($data['limit'] ?? 20),
                    $data['cursor'] ?? null
                );
            }
        );
    }

    private function showFor(
        Request $request,
        string $role,
        string $id
    ): JsonResponse {
        return $this->execute(
            $request,
            $role,
            function (string $uid) use (
                $request,
                $role,
                $id
            ): array {
                $this->validateEmpty($request);

                return $this->refunds->detail(
                    $this->firestore,
                    $uid,
                    $role,
                    $id
                );
            }
        );
    }

    private function validateBody(
        Request $request,
        array $rules
    ): array {
        if (
            $request->query() !== [] ||
            $request->files->count() > 0
        ) {
            throw new DomainException(
                'Parametros no permitidos.',
                422
            );
        }

        $data = $request->all();

        if (
            array_diff(
                array_keys($data),
                array_keys($rules)
            ) !== []
        ) {
            throw new DomainException(
                'La solicitud contiene campos no permitidos.',
                422
            );
        }

        if (is_string($data['reason'] ?? null)) {
            $data['reason'] = trim(
                $data['reason']
            );
        }

        $validator = Validator::make(
            $data,
            $rules
        );

        if ($validator->fails()) {
            throw new DomainException(
                'Los datos proporcionados no son validos.',
                422
            );
        }

        return $validator->validated();
    }

    private function validateEmpty(
        Request $request
    ): void {
        if ($request->all() !== []) {
            throw new DomainException(
                'Parametros no permitidos.',
                422
            );
        }
    }

    private function execute(
        Request $request,
        string $role,
        callable $operation
    ): JsonResponse {
        $uid = $request->attributes->get(
            'firebase_uid'
        );

        if (
            !is_string($uid) ||
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $uid
            ) !== 1
        ) {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if (
            $request->attributes->get(
                'firebase_role'
            ) !== $role
        ) {
            return $this->respond([
                'message' => 'No tienes permisos.',
            ], 403);
        }

        try {
            $this->refunds->ensureEnabled(
                $this->firestore
            );

            $result = $operation($uid);

            $code = $result['code'] ?? 200;

            unset($result['code']);

            return $this->respond(
                $result,
                $code
            );

        } catch (AbortedException $exception) {
            return $this->respond([
                'message' =>
                    'La solicitud esta siendo procesada. Intenta nuevamente.',
            ], 503)->header(
                'Retry-After',
                '1'
            );

        } catch (DomainException $exception) {
            $code = $exception->getCode();

            if (!in_array(
                $code,
                [403, 404, 409, 422, 503],
                true
            )) {
                $code = 500;
            }

            return $this->respond([
                'message' => $code === 500
                    ? 'No fue posible procesar la solicitud.'
                    : $exception->getMessage(),
            ], $code);

        } catch (Throwable $exception) {
            Log::error(
                'Error en devoluciones BluePass',
                [
                    'exception' => get_class(
                        $exception
                    ),
                    'actorRole' => $role,
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible procesar la solicitud.',
            ], 500);
        }
    }

    private function respond(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header(
                'Cache-Control',
                'private, no-store'
            );
    }
}