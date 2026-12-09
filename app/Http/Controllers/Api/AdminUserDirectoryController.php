<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FieldPath;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class AdminUserDirectoryController extends Controller
{
    private const ROLES = [
        'customer',
        'seller',
        'staff',
        'admin',
    ];

    private const STATUSES = [
        'active',
        'inactive',
        'suspended',
        'deletion_pending',
    ];

    private const SCAN_LIMIT = 200;

    /**
     * Consultar usuarios con filtros administrativos.
     */
    public function index(
        Request $request,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->listUsers(
            $request,
            $firestore
        );
    }

    /**
     * Consultar exclusivamente vendedores.
     */
    public function sellers(
        Request $request,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->listUsers(
            $request,
            $firestore,
            'seller'
        );
    }

    /**
     * Procesar filtros y paginacion.
     */
    private function listUsers(
        Request $request,
        FirestoreClient $firestore,
        ?string $forcedRole = null
    ): JsonResponse {
        $uid = $request->attributes->get(
            'firebase_uid'
        );

        $role = $request->attributes->get(
            'firebase_role'
        );

        if (!$this->validId($uid)) {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if ($role !== 'admin') {
            return $this->respond([
                'message' => 'No tienes permisos administrativos.',
            ], 403);
        }

        $parameters = $request->query();

        $allowedFields = [
            'status',
            'search',
            'limit',
            'cursor',
        ];

        if ($forcedRole === null) {
            $allowedFields[] = 'role';
        }

        if (
            array_diff(
                array_keys($parameters),
                $allowedFields
            ) ||
            array_diff(
                array_keys($request->all()),
                $allowedFields
            )
        ) {
            return $this->respond([
                'message' => 'Parametros no permitidos.',
            ], 422);
        }

        if (
            isset($parameters['search']) &&
            is_string($parameters['search'])
        ) {
            $parameters['search'] = trim(
                $parameters['search']
            );
        }

        $validator = Validator::make(
            $parameters,
            [
                'role' => [
                    'sometimes',
                    'required',
                    'string',
                    'in:' . implode(',', self::ROLES),
                ],
                'status' => [
                    'sometimes',
                    'required',
                    'string',
                    'in:' . implode(',', self::STATUSES),
                ],
                'search' => [
                    'sometimes',
                    'required',
                    'string',
                    'min:2',
                    'max:100',
                ],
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
            return $this->respond([
                'message' => 'Parametros de consulta invalidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $filters = $validator->validated();

        $selectedRole = $forcedRole
            ?? ($filters['role'] ?? null);

        $selectedStatus = $filters['status']
            ?? null;

        $search = isset($filters['search'])
            ? mb_strtolower(
                $filters['search'],
                'UTF-8'
            )
            : null;

        $limit = (int) ($filters['limit'] ?? 20);

        try {
            $collection = $firestore
                ->collection('users');

            $query = $collection;

            // Aplicar el filtro de rol directamente en Firestore.
            if ($selectedRole !== null) {
                $query = $query->where(
                    'role',
                    '=',
                    $selectedRole
                );
            }

            // Aplicar el estado directamente cuando no hay rol.
            if (
                $selectedRole === null &&
                $selectedStatus !== null
            ) {
                $query = $query->where(
                    'status',
                    '=',
                    $selectedStatus
                );
            }

            $query = $query
                ->orderBy(FieldPath::documentId())
                ->limit(self::SCAN_LIMIT + 1);

            if (isset($filters['cursor'])) {
                $cursor = $collection
                    ->document($filters['cursor'])
                    ->snapshot();

                if (!$cursor->exists()) {
                    return $this->respond([
                        'message' => 'El cursor no es valido.',
                    ], 422);
                }

                $query = $query->startAfter(
                    $cursor
                );
            }

            $users = [];

            $scanned = 0;

            $lastId = null;

            $hasNextPage = false;

            foreach (
                $query->documents()
                as $document
            ) {
                if (!$document->exists()) {
                    continue;
                }

                // Limitar las lecturas y conservar la paginacion.
                if (
                    $scanned >= self::SCAN_LIMIT ||
                    count($users) >= $limit
                ) {
                    $hasNextPage = true;

                    break;
                }

                $scanned++;

                $lastId = $document->id();

                $data = $document->data();

                if (!$this->validProfile(
                    $lastId,
                    $data
                )) {
                    continue;
                }

                if (
                    $selectedRole !== null &&
                    $data['role'] !== $selectedRole
                ) {
                    continue;
                }

                if (
                    $selectedStatus !== null &&
                    $data['status'] !== $selectedStatus
                ) {
                    continue;
                }

                if (
                    $search !== null &&
                    !$this->matchesSearch(
                        $data,
                        $search
                    )
                ) {
                    continue;
                }

                $users[] = $this->formatUser(
                    $lastId,
                    $data
                );
            }

            return $this->respond([
                'message' => 'Usuarios consultados correctamente.',
                'users' => $users,
                'count' => count($users),
                'pagination' => [
                    'limit' => $limit,
                    'hasNextPage' => $hasNextPage,
                    'nextCursor' => $hasNextPage
                        ? $lastId
                        : null,
                ],
                'filters' => [
                    'role' => $selectedRole,
                    'status' => $selectedStatus,
                    'search' => $filters['search']
                        ?? null,
                ],
            ]);
        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar usuarios administrativos',
                [
                    'exception' => get_class(
                        $exception
                    ),
                ]
            );

            return $this->respond([
                'message' => 'No fue posible consultar los usuarios.',
            ], 500);
        }
    }

    /**
     * Buscar coincidencias por nombre o correo.
     */
    private function matchesSearch(
        array $data,
        string $search
    ): bool {
        $name = mb_strtolower(
            $data['name'],
            'UTF-8'
        );

        $email = mb_strtolower(
            $data['email'],
            'UTF-8'
        );

        return str_contains($name, $search) ||
            str_contains($email, $search);
    }

    /**
     * Validar identificadores de usuarios.
     */
    private function validId(
        mixed $id
    ): bool {
        return is_string($id) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) === 1;
    }

    /**
     * Validar la consistencia de los perfiles.
     */
    private function validProfile(
        string $id,
        mixed $data
    ): bool {
        return is_array($data) &&
            ($data['authSubject'] ?? null) === $id &&
            is_string($data['name'] ?? null) &&
            is_string($data['email'] ?? null) &&
            in_array(
                $data['role'] ?? null,
                self::ROLES,
                true
            ) &&
            in_array(
                $data['status'] ?? null,
                self::STATUSES,
                true
            );
    }

    /**
     * Exponer solamente informacion autorizada.
     */
    private function formatUser(
        string $id,
        array $data
    ): array {
        return [
            'id' => $id,
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
            'status' => $data['status'],
            'createdAt' => $this->formatDate(
                $data['createdAt'] ?? null
            ),
            'updatedAt' => $this->formatDate(
                $data['updatedAt'] ?? null
            ),
        ];
    }

    /**
     * Convertir fechas a ISO 8601.
     */
    private function formatDate(
        mixed $value
    ): ?string {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? $value->format(DateTimeInterface::ATOM)
            : null;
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