<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class EventStaffController extends Controller
{
    /**
     * Consultar el personal asignado a un evento.
     */
    public function index(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        if ($error = $this->authorize(
            $request,
            ['admin', 'seller']
        )) {
            return $error;
        }

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        if ($request->all() !== []) {
            return $this->respond([
                'message' => 'Parametros no permitidos.',
            ], 422);
        }

        try {
            $eventRef = $firestore
                ->collection('events')
                ->document($id);

            $snapshot = $eventRef->snapshot();

            if (!$snapshot->exists()) {
                return $this->notFound();
            }

            $event = $snapshot->data();

            $uid = $request->attributes->get(
                'firebase_uid'
            );

            $role = $request->attributes->get(
                'firebase_role'
            );

            $sellerId = $event['sellerId'] ?? null;

            if (!$this->validId($sellerId)) {
                return $this->notFound();
            }

            if (
                $role === 'seller' &&
                $sellerId !== $uid
            ) {
                return $this->notFound();
            }

            $assignments = [];

            $documents = $eventRef
                ->collection('staffAssignments')
                ->documents();

            foreach ($documents as $document) {
                if (!$document->exists()) {
                    continue;
                }

                $data = $document->data();

                if (!$this->validAssignment(
                    $data,
                    $id,
                    $sellerId,
                    $document->id()
                )) {
                    continue;
                }

                $staffSnapshot = $firestore
                    ->collection('users')
                    ->document($data['staffId'])
                    ->snapshot();

                $staff = $staffSnapshot->exists()
                    ? $staffSnapshot->data()
                    : [];

                $validStaff =
                    ($staff['authSubject'] ?? null)
                        === $data['staffId'] &&
                    ($staff['role'] ?? null)
                        === 'staff';

                $assignments[] = array_merge(
                    $this->formatAssignment($data),
                    [
                        'staff' => [
                            'id' => $data['staffId'],
                            'name' => $validStaff
                                ? ($staff['name'] ?? null)
                                : null,
                            'status' => $validStaff
                                ? ($staff['status'] ?? null)
                                : null,
                        ],
                        ...($role === 'seller' ? [
                            'canReactivate' =>
                                $data['status'] === 'inactive' &&
                                $validStaff &&
                                ($staff['status'] ?? null) === 'active' &&
                                ($data['revokedBy'] ?? null) === $uid &&
                                ($data['revokedByRole'] ?? null) === 'seller' &&
                                ($data['revokedAt'] ?? null) instanceof Timestamp &&
                                ($data['sellerRevokedAt'] ?? null) instanceof Timestamp &&
                                $data['revokedAt']->get()->format('U.u') ===
                                    $data['sellerRevokedAt']->get()->format('U.u'),
                        ] : []),
                        'isAccessAllowed' =>
                            $validStaff &&
                            ($staff['status'] ?? null)
                                === 'active' &&
                            $data['status'] === 'active',
                    ]
                );
            }

            return $this->respond([
                'message' => 'Personal consultado correctamente.',
                'eventId' => $id,
                'assignments' => $assignments,
                'count' => count($assignments),
            ]);
        } catch (Throwable $exception) {
            return $this->failure($exception);
        }
    }

    /**
     * Asignar personal autorizado a un evento.
     */
    public function store(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        if ($error = $this->authorize(
            $request,
            ['admin']
        )) {
            return $error;
        }

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        $input = $request->all();

        if (
            $request->query() !== [] ||
            array_diff(
                array_keys($input),
                ['staffId']
            ) ||
            !$this->validId(
                $input['staffId'] ?? null
            )
        ) {
            return $this->respond([
                'message' => 'Los datos no son validos.',
                'errors' => [
                    'staffId' => [
                        'Debes proporcionar un identificador valido.',
                    ],
                ],
            ], 422);
        }

        $staffId = $input['staffId'];

        $actorId = $request->attributes->get(
            'firebase_uid'
        );

        try {
            $eventRef = $firestore
                ->collection('events')
                ->document($id);

            $users = $firestore
                ->collection('users');

            $actorRef = $users->document($actorId);
            $staffRef = $users->document($staffId);

            $assignmentRef = $eventRef
                ->collection('staffAssignments')
                ->document($staffId);

            $auditRef = $firestore
                ->collection('audit_logs')
                ->newDocument();

            $result = (new \App\Services\FirestoreTransactionService())->run($firestore,
                function (Transaction $transaction) use (
                    $eventRef,
                    $actorRef,
                    $staffRef,
                    $assignmentRef,
                    $auditRef,
                    $actorId,
                    $staffId,
                    $id,
                    $users
                ): array {
                    // Comprobar nuevamente al administrador.
                    $actorSnapshot = $transaction
                        ->snapshot($actorRef);

                    $actor = $actorSnapshot->exists()
                        ? $actorSnapshot->data()
                        : [];

                    if (
                        ($actor['authSubject'] ?? null)
                            !== $actorId ||
                        ($actor['role'] ?? null)
                            !== 'admin' ||
                        ($actor['status'] ?? null)
                            !== 'active'
                    ) {
                        return [
                            'code' => 403,
                            'message' => 'Administrador no autorizado.',
                        ];
                    }

                    $eventSnapshot = $transaction
                        ->snapshot($eventRef);

                    if (!$eventSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'El evento no existe.',
                        ];
                    }

                    $event = $eventSnapshot->data();

                    $sellerId = $event['sellerId']
                        ?? null;

                    if (!$this->validId($sellerId)) {
                        return [
                            'code' => 409,
                            'message' => 'El evento no tiene un vendedor valido.',
                        ];
                    }

                    // Verificar al propietario del evento.
                    $sellerSnapshot = $transaction
                        ->snapshot(
                            $users->document($sellerId)
                        );

                    $seller = $sellerSnapshot->exists()
                        ? $sellerSnapshot->data()
                        : [];

                    if (
                        ($seller['authSubject'] ?? null)
                            !== $sellerId ||
                        ($seller['role'] ?? null)
                            !== 'seller' ||
                        ($seller['status'] ?? null)
                            !== 'active'
                    ) {
                        return [
                            'code' => 409,
                            'message' => 'El organizador no esta activo.',
                        ];
                    }

                    $staffSnapshot = $transaction
                        ->snapshot($staffRef);

                    if (!$staffSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'El usuario no existe.',
                        ];
                    }

                    $staff = $staffSnapshot->data();

                    if (
                        ($staff['authSubject'] ?? null)
                            !== $staffId ||
                        ($staff['role'] ?? null)
                            !== 'staff' ||
                        ($staff['status'] ?? null)
                            !== 'active'
                    ) {
                        return [
                            'code' => 409,
                            'message' => 'El usuario no es personal de acceso activo.',
                        ];
                    }

                    $existing = $transaction
                        ->snapshot($assignmentRef);

                    if ($existing->exists()) {
                        $data = $existing->data();

                        if (
                            !$this->validAssignment(
                                $data,
                                $id,
                                $sellerId,
                                $staffId
                            ) ||
                            $data['status'] !== 'active'
                        ) {
                            return [
                                'code' => 409,
                                'message' => 'La asignacion requiere revision.',
                            ];
                        }

                        return [
                            'code' => 200,
                            'message' => 'El personal ya esta asignado.',
                            'created' => false,
                            'assignment' =>
                                $this->formatAssignment(
                                    $data
                                ),
                        ];
                    }

                    // Crear una asignacion unica por usuario.
                    $assignment = [
                        'eventId' => $id,
                        'sellerId' => $sellerId,
                        'staffId' => $staffId,
                        'status' => 'active',
                        'assignedBy' => $actorId,
                        'createdAt' =>
                            FieldValue::serverTimestamp(),
                        'updatedAt' =>
                            FieldValue::serverTimestamp(),
                    ];

                    $transaction->create(
                        $assignmentRef,
                        $assignment
                    );

                    // Registrar la accion en la misma transaccion.
                    $audit = (new \App\Services\AuditLogger())
                        ->prepareStaffAssignment(
                            'created',
                            $id,
                            $sellerId,
                            $staffId,
                            $actorId,
                            'admin'
                        );

                    if ($audit === null) {
                        throw new \RuntimeException(
                            'No fue posible preparar la auditoria.'
                        );
                    }

                    $transaction->create(
                        $auditRef,
                        $audit
                    );

                    return [
                        'code' => 201,
                        'message' => 'Personal asignado correctamente.',
                        'created' => true,
                    ];
                }
            );

            $code = $result['code'];

            unset($result['code']);

            if ($code === 201) {
                $snapshot = $assignmentRef->snapshot();

                $result['assignment'] =
                    $this->formatAssignment(
                        $snapshot->data()
                    );
            }

            return $this->respond($result, $code);
        } catch (Throwable $exception) {
            return $this->failure($exception);
        }
    }

    /**
     * Consultar los eventos asignados al personal autenticado.
     */
    public function myEvents(
        Request $request,
        FirestoreClient $firestore
    ): JsonResponse {
        if ($error = $this->authorize(
            $request,
            ['staff']
        )) {
            return $error;
        }

        if ($request->all() !== []) {
            return $this->respond([
                'message' => 'Parametros no permitidos.',
            ], 422);
        }

        $uid = $request->attributes->get(
            'firebase_uid'
        );

        try {
            $documents = $firestore
                ->collectionGroup('staffAssignments')
                ->where('staffId', '=', $uid)
                ->documents();

            $events = [];

            foreach ($documents as $document) {
                if (!$document->exists()) {
                    continue;
                }

                $data = $document->data();

                $eventId = $data['eventId'] ?? null;
                $sellerId = $data['sellerId'] ?? null;

                if (
                    !$this->validId($eventId) ||
                    !$this->validId($sellerId) ||
                    $document->id() !== $uid ||
                    !$this->validAssignment(
                        $data,
                        $eventId,
                        $sellerId,
                        $uid
                    ) ||
                    $data['status'] !== 'active'
                ) {
                    continue;
                }

                $expectedRef = $firestore
                    ->collection('events')
                    ->document($eventId)
                    ->collection('staffAssignments')
                    ->document($uid);

                if (
                    $document->reference()->path()
                        !== $expectedRef->path()
                ) {
                    continue;
                }

                $eventSnapshot = $firestore
                    ->collection('events')
                    ->document($eventId)
                    ->snapshot();

                if (!$eventSnapshot->exists()) {
                    continue;
                }

                $event = $eventSnapshot->data();

                if (
                    ($event['sellerId'] ?? null)
                        !== $sellerId
                ) {
                    continue;
                }

                $sellerSnapshot = $firestore
                    ->collection('users')
                    ->document($sellerId)
                    ->snapshot();

                $seller = $sellerSnapshot->exists()
                    ? $sellerSnapshot->data()
                    : [];

                if (
                    ($seller['authSubject'] ?? null)
                        !== $sellerId ||
                    ($seller['role'] ?? null)
                        !== 'seller' ||
                    ($seller['status'] ?? null)
                        !== 'active'
                ) {
                    continue;
                }

                $events[] = [
                    'id' => $eventId,
                    'name' => $event['name'] ?? null,
                    'venue' => $event['venue'] ?? null,
                    'date' => $this->formatDate(
                        $event['date'] ?? null
                    ),
                    'endAt' => $this->formatDate(
                        $event['endAt'] ?? null
                    ),
                    'status' => $event['status'] ?? null,
                    'assignmentStatus' => 'active',
                ];
            }

            return $this->respond([
                'message' => 'Eventos asignados consultados correctamente.',
                'events' => $events,
                'count' => count($events),
            ]);
        } catch (Throwable $exception) {
            return $this->failure($exception);
        }
    }

    /**
     * Verificar la identidad y los roles permitidos.
     */
    private function authorize(
        Request $request,
        array $roles
    ): ?JsonResponse {
        $uid = $request->attributes->get(
            'firebase_uid'
        );

        if (!$this->validId($uid)) {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if (!in_array(
            $request->attributes->get('firebase_role'),
            $roles,
            true
        )) {
            return $this->respond([
                'message' => 'No tienes permisos.',
            ], 403);
        }

        return null;
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) === 1;
    }

    private function validAssignment(
        mixed $data,
        string $eventId,
        string $sellerId,
        string $staffId
    ): bool {
        return is_array($data) &&
            ($data['eventId'] ?? null) === $eventId &&
            ($data['sellerId'] ?? null) === $sellerId &&
            ($data['staffId'] ?? null) === $staffId &&
            $this->validId($staffId) &&
            $this->validId(
                $data['assignedBy'] ?? null
            ) &&
            in_array(
                $data['status'] ?? null,
                ['active', 'inactive'],
                true
            );
    }

    private function formatAssignment(
        array $data
    ): array {
        return [
            'eventId' => $data['eventId'],
            'sellerId' => $data['sellerId'],
            'staffId' => $data['staffId'],
            'status' => $data['status'],
            'assignedBy' => $data['assignedBy'],
            'createdAt' => $this->formatDate(
                $data['createdAt'] ?? null
            ),
            'updatedAt' => $this->formatDate(
                $data['updatedAt'] ?? null
            ),
        ];
    }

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

    private function notFound(): JsonResponse
    {
        return $this->respond([
            'message' => 'El evento no existe.',
        ], 404);
    }

    private function failure(
        Throwable $exception
    ): JsonResponse {
        Log::error(
            'Error en la gestion de personal de acceso',
            [
                'exception' => get_class($exception),
            ]
        );

        return $this->respond([
            'message' => 'No fue posible completar la operacion.',
        ], 500);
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