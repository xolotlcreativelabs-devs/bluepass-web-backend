<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AdminReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class AdminReviewController extends Controller
{
    public function index(
        Request $request,
        AdminReviewService $service
    ): JsonResponse {
        $denied = $this->authorizeAdmin($request);

        if ($denied !== null) {
            return $denied;
        }

        $validator = Validator::make(
            $request->query(),
            [
                'search' => 'nullable|string|max:180',

                'eventId' => [
                    'nullable',
                    'string',
                    'regex:/^[A-Za-z0-9_-]{1,128}$/D',
                ],

                'sellerId' => [
                    'nullable',
                    'string',
                    'regex:/^[A-Za-z0-9_-]{1,128}$/D',
                ],

                'rating' => 'nullable|integer|min:1|max:5',

                'status' =>
                    'nullable|in:all,published,hidden',

                'page' =>
                    'sometimes|integer|min:1|max:1000000',

                'perPage' =>
                    'sometimes|integer|min:1|max:100',

                'sortBy' =>
                    'sometimes|in:createdAt,updatedAt,rating,eventName,sellerName,buyerName,status',

                'sortOrder' =>
                    'sometimes|in:asc,desc',

                'sortDirection' =>
                    'sometimes|in:asc,desc',
            ]
        );

        if ($validator->fails()) {
            return $this->privateResponse([
                'message' => 'Los filtros no son validos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $filters = $validator->validated();

        if (
            array_diff(
                array_keys($request->query()),
                [
                    'search',
                    'eventId',
                    'sellerId',
                    'rating',
                    'status',
                    'page',
                    'perPage',
                    'sortBy',
                    'sortOrder',
                    'sortDirection',
                ]
            )
        ) {
            return $this->privateResponse([
                'message' =>
                    'La consulta contiene parametros no validos.',
            ], 422);
        }

        if (
            isset(
                $filters['sortOrder'],
                $filters['sortDirection']
            ) &&
            $filters['sortOrder'] !==
                $filters['sortDirection']
        ) {
            return $this->privateResponse([
                'message' =>
                    'Los parametros de ordenamiento son inconsistentes.',
            ], 422);
        }

        $filters['sortOrder'] =
            $filters['sortOrder'] ??
            $filters['sortDirection'] ??
            'desc';

        try {
            return $this->privateResponse(
                array_merge(
                    [
                        'message' =>
                            'Resenas consultadas correctamente.',
                    ],
                    $service->directory($filters)
                )
            );
        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar directorio administrativo de resenas',
                [
                    'exception' =>
                        get_class($exception),
                ]
            );

            return $this->privateResponse([
                'message' =>
                    'No fue posible consultar las resenas.',
            ], 500);
        }
    }

    public function show(
        Request $request,
        string $eventId,
        string $reviewId,
        AdminReviewService $service
    ): JsonResponse {
        $denied = $this->authorizeAdmin($request);

        if ($denied !== null) {
            return $denied;
        }

        if ($request->query() !== []) {
            return $this->privateResponse([
                'message' =>
                    'La consulta contiene parametros no validos.',
            ], 422);
        }

        try {
            $result = $service->detail(
                $eventId,
                $reviewId
            );

            if ($result === null) {
                return $this->privateResponse([
                    'message' => 'La resena no existe.',
                ], 404);
            }

            return $this->privateResponse(
                array_merge(
                    [
                        'message' =>
                            'Resena consultada correctamente.',
                    ],
                    $result
                )
            );
        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar detalle administrativo de resena',
                [
                    'exception' =>
                        get_class($exception),
                ]
            );

            return $this->privateResponse([
                'message' =>
                    'No fue posible consultar la resena.',
            ], 500);
        }
    }

    private function authorizeAdmin(
        Request $request
    ): ?JsonResponse {
        $uid = $request->attributes->get(
            'firebase_uid'
        );

        $role = $request->attributes->get(
            'firebase_role'
        );

        $profile = $request->attributes->get(
            'firebase_profile'
        );

        if (!is_string($uid) || $uid === '') {
            return $this->privateResponse([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if (
            $role !== 'admin' ||
            !is_array($profile) ||
            ($profile['status'] ?? null) !== 'active' ||
            ($profile['role'] ?? null) !== 'admin' ||
            ($profile['authSubject'] ?? null) !== $uid
        ) {
            return $this->privateResponse([
                'message' =>
                    'No tienes permisos para consultar resenas administrativas.',
            ], 403);
        }

        return null;
    }

    private function privateResponse(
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