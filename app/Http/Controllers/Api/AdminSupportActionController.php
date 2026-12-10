<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FirestoreTransactionService;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class AdminSupportActionController extends Controller
{
    /**
     * Registrar una accion de atencion administrativa.
     */
    public function store(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        if (!$this->isAdmin($request)) {
            return $this->unauthorized($request);
        }

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        if ($request->query() !== []) {
            return $this->invalidParameters();
        }

        $input = $request->all();

        if (array_diff(
            array_keys($input),
            ['status', 'note']
        )) {
            return response()->json([
                'message' =>
                    'La solicitud contiene campos no permitidos.',
            ], 422);
        }

        if (is_string($input['note'] ?? null)) {
            $input['note'] = trim($input['note']);
        }

        $validator = Validator::make($input, [
            'status' => [
                'required',
                'string',
                Rule::in([
                    'in_progress',
                    'resolved',
                    'closed',
                ]),
            ],
            'note' => [
                'required',
                'string',
                'min:10',
                'max:2000',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' =>
                    'Los datos de atencion no son validos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        $actorId = $request->attributes->get(
            'firebase_uid'
        );

        $newStatus = $validated['status'];

        $note = $validated['note'];

        try {
            $adminReference = $firestore
                ->collection('users')
                ->document($actorId);

            $supportReference = $firestore
                ->collection('support_requests')
                ->document($id);

            $actionReference = $supportReference
                ->collection('actions')
                ->newDocument();

            $auditReference = $firestore
                ->collection('audit_logs')
                ->document($actionReference->id());

            // Registrar el cambio y su historial juntos.
            $result = (new FirestoreTransactionService())->run(
                $firestore,
                function (Transaction $transaction) use (
                    $firestore,
                    $adminReference,
                    $supportReference,
                    $actionReference,
                    $auditReference,
                    $actorId,
                    $id,
                    $newStatus,
                    $note
                ): array {
                    // Volver a verificar el permiso administrativo.
                    $adminSnapshot = $transaction->snapshot(
                        $adminReference
                    );

                    if (!$adminSnapshot->exists()) {
                        return [
                            'status' => 403,
                            'message' =>
                                'No tienes permisos administrativos.',
                        ];
                    }

                    $admin = $adminSnapshot->data();

                    if (
                        ($admin['authSubject'] ?? null) !== $actorId ||
                        ($admin['role'] ?? null) !== 'admin' ||
                        ($admin['status'] ?? null) !== 'active'
                    ) {
                        return [
                            'status' => 403,
                            'message' =>
                                'No tienes permisos administrativos.',
                        ];
                    }

                    $snapshot = $transaction->snapshot(
                        $supportReference
                    );

                    if (!$snapshot->exists()) {
                        return [
                            'status' => 404,
                            'message' =>
                                'La solicitud de soporte no existe.',
                        ];
                    }

                    $support = $snapshot->data();

                    if (!$this->validSupport($support)) {
                        return [
                            'status' => 404,
                            'message' =>
                                'La solicitud de soporte no existe.',
                        ];
                    }

                    $previousStatus = $support['status'];

                    if (!$this->validTransition(
                        $previousStatus,
                        $newStatus
                    )) {
                        return [
                            'status' => 409,
                            'message' =>
                                'El cambio de estado no esta permitido.',
                        ];
                    }

                    $orderId = $support['orderId'] ?? null;

                    // Comprobar el vinculo original con el pedido.
                    if ($orderId !== null) {
                        $orderReference = $firestore
                            ->collection('orders')
                            ->document($orderId);

                        $orderSnapshot = $transaction->snapshot(
                            $orderReference
                        );

                        if (
                            !$orderSnapshot->exists() ||
                            ($orderSnapshot->data()['userId'] ?? null)
                                !== $support['userId']
                        ) {
                            return [
                                'status' => 409,
                                'message' =>
                                    'La incidencia contiene un pedido inconsistente.',
                            ];
                        }
                    }

                    // Actualizar solamente los campos administrativos.
                    $updates = [
                        [
                            'path' => 'status',
                            'value' => $newStatus,
                        ],
                        [
                            'path' => 'updatedAt',
                            'value' =>
                                FieldValue::serverTimestamp(),
                        ],
                        [
                            'path' => 'lastActionBy',
                            'value' => $actorId,
                        ],
                        [
                            'path' => 'lastActionAt',
                            'value' =>
                                FieldValue::serverTimestamp(),
                        ],
                    ];

                    if ($newStatus === 'resolved') {
                        $updates[] = [
                            'path' => 'resolution',
                            'value' => $note,
                        ];

                        $updates[] = [
                            'path' => 'resolvedBy',
                            'value' => $actorId,
                        ];

                        $updates[] = [
                            'path' => 'resolvedAt',
                            'value' =>
                                FieldValue::serverTimestamp(),
                        ];
                    }

                    if ($newStatus === 'closed') {
                        $updates[] = [
                            'path' => 'closedBy',
                            'value' => $actorId,
                        ];

                        $updates[] = [
                            'path' => 'closedAt',
                            'value' =>
                                FieldValue::serverTimestamp(),
                        ];
                    }

                    // Conservar el historial de atencion.
                    $transaction->create(
                        $actionReference,
                        [
                            'supportRequestId' => $id,
                            'actorId' => $actorId,
                            'actorRole' => 'admin',
                            'previousStatus' => $previousStatus,
                            'status' => $newStatus,
                            'note' => $note,
                            'createdAt' =>
                                FieldValue::serverTimestamp(),
                        ]
                    );

                    // Registrar auditoria sin copiar notas privadas.
                    $transaction->create(
                        $auditReference,
                        [
                            'action' => 'updated',
                            'result' => 'success',
                            'schemaVersion' => 1,
                            'resourceType' => 'support_requests',
                            'resourceId' => $id,
                            'actorId' => $actorId,
                            'actorRole' => 'admin',
                            'changedFields' => array_column(
                                $updates,
                                'path'
                            ),
                            'supportActionId' =>
                                $actionReference->id(),
                            'previousStatus' => $previousStatus,
                            'status' => $newStatus,
                            'createdAt' =>
                                FieldValue::serverTimestamp(),
                        ]
                    );

                    $transaction->update(
                        $supportReference,
                        $updates
                    );

                    return [
                        'status' => 201,
                        'previousStatus' => $previousStatus,
                    ];
                }
            );

            if ($result['status'] !== 201) {
                return response()->json([
                    'message' => $result['message'],
                ], $result['status']);
            }

            return response()->json([
                'message' =>
                    'Accion de atencion registrada correctamente.',
                'supportRequest' => [
                    'id' => $id,
                    'status' => $newStatus,
                ],
                'action' => [
                    'id' => $actionReference->id(),
                    'actorId' => $actorId,
                    'actorRole' => 'admin',
                    'previousStatus' =>
                        $result['previousStatus'],
                    'status' => $newStatus,
                    'note' => $note,
                ],
            ], 201)->header(
                'Cache-Control',
                'private, no-store'
            );

        } catch (Throwable $exception) {
            Log::error(
                'Error al registrar atencion de soporte BluePass',
                [
                    'exception' => get_class($exception),
                ]
            );

            return response()->json([
                'message' =>
                    'No fue posible registrar la atencion.',
            ], 500);
        }
    }

    /**
     * Consultar el historial de atencion.
     */
    public function index(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        if (!$this->isAdmin($request)) {
            return $this->unauthorized($request);
        }

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        $parameters = $request->query();

        if (array_diff(
            array_keys($parameters),
            ['limit']
        )) {
            return $this->invalidParameters();
        }

        $validator = Validator::make(
            $parameters,
            [
                'limit' => [
                    'sometimes',
                    'required',
                    'integer',
                    'min:1',
                    'max:50',
                ],
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'message' =>
                    'Los parametros de consulta no son validos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $limit = (int) (
            $validator->validated()['limit'] ?? 20
        );

        try {
            $reference = $firestore
                ->collection('support_requests')
                ->document($id);

            $snapshot = $reference->snapshot();

            if (
                !$snapshot->exists() ||
                !$this->validSupport($snapshot->data())
            ) {
                return $this->notFound();
            }

            $documents = $reference
                ->collection('actions')
                ->orderBy('createdAt', 'DESCENDING')
                ->limit($limit)
                ->documents();

            $actions = [];

            foreach ($documents as $document) {
                if (!$document->exists()) {
                    continue;
                }

                $data = $document->data();

                if (
                    ($data['supportRequestId'] ?? null) !== $id ||
                    ($data['actorRole'] ?? null) !== 'admin' ||
                    !is_string($data['actorId'] ?? null) ||
                    !is_string($data['note'] ?? null)
                ) {
                    continue;
                }

                $actions[] = [
                    'id' => $document->id(),
                    'actorId' => $data['actorId'],
                    'actorRole' => $data['actorRole'],
                    'previousStatus' =>
                        $data['previousStatus'] ?? null,
                    'status' => $data['status'] ?? null,
                    'note' => $data['note'],
                    'createdAt' => $this->formatTimestamp(
                        $data['createdAt'] ?? null
                    ),
                ];
            }

            return response()->json([
                'message' =>
                    'Historial de atencion consultado correctamente.',
                'supportRequestId' => $id,
                'actions' => $actions,
                'count' => count($actions),
            ], 200)->header(
                'Cache-Control',
                'private, no-store'
            );

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar historial de soporte BluePass',
                [
                    'exception' => get_class($exception),
                ]
            );

            return response()->json([
                'message' =>
                    'No fue posible consultar el historial.',
            ], 500);
        }
    }

    /**
     * Verificar identidad y rol administrativo.
     */
    private function isAdmin(Request $request): bool
    {
        return $this->validId(
            $request->attributes->get('firebase_uid')
        ) && $request->attributes->get(
            'firebase_role'
        ) === 'admin';
    }

    /**
     * Validar identificadores de documentos.
     */
    private function validId(mixed $id): bool
    {
        return is_string($id) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) === 1;
    }

    /**
     * Verificar los datos originales de la incidencia.
     */
    private function validSupport(mixed $data): bool
    {
        if (!is_array($data)) {
            return false;
        }

        $orderId = $data['orderId'] ?? null;

        return $this->validId(
            $data['userId'] ?? null
        ) &&
            is_string($data['category'] ?? null) &&
            trim($data['category']) !== '' &&
            is_string($data['description'] ?? null) &&
            trim($data['description']) !== '' &&
            in_array(
                $data['status'] ?? null,
                [
                    'pending',
                    'in_progress',
                    'resolved',
                    'closed',
                ],
                true
            ) &&
            (
                $orderId === null ||
                $this->validId($orderId)
            );
    }

    /**
     * Controlar los cambios de estado permitidos.
     */
    private function validTransition(
        string $previous,
        string $next
    ): bool {
        $allowed = [
            'pending' => [
                'in_progress',
            ],
            'in_progress' => [
                'in_progress',
                'resolved',
            ],
            'resolved' => [
                'closed',
            ],
            'closed' => [],
        ];

        return in_array(
            $next,
            $allowed[$previous] ?? [],
            true
        );
    }

    /**
     * Convertir fechas a ISO 8601.
     */
    private function formatTimestamp(
        mixed $value
    ): ?string {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(
                DateTimeInterface::ATOM
            );
        }

        return null;
    }

    private function unauthorized(
        Request $request
    ): JsonResponse {
        $uid = $request->attributes->get(
            'firebase_uid'
        );

        return response()->json([
            'message' =>
                'No tienes permisos para administrar incidencias.',
        ], is_string($uid) && $uid !== ''
            ? 403
            : 401);
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'message' =>
                'La solicitud de soporte no existe.',
        ], 404);
    }

    private function invalidParameters(): JsonResponse
    {
        return response()->json([
            'message' =>
                'La consulta contiene parametros no permitidos.',
        ], 422);
    }
}