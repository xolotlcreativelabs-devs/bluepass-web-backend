<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class SellerStaffController extends Controller
{
    private const MAX_EVENTS = 500;

    private const MAX_ASSIGNMENTS = 10000;

    public function index(
        Request $request,
        FirestoreClient $firestore
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');

        if (!$this->validId($uid)) {
            return $this->respond([
                'message' => 'Debes iniciar sesión.',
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
            $request->all() !== [] ||
            (
                trim($request->getContent()) !== '' &&
                !(
                    $request->isJson() &&
                    in_array(
                        trim($request->getContent()),
                        ['[]', '{}'],
                        true
                    )
                )
            )
        ) {
            return $this->respond([
                'message' => 'Parámetros no permitidos.',
            ], 422);
        }

        try {
            $users = $firestore->collection('users');

            $sellerRef = $users->document($uid);
            $seller = $sellerRef->snapshot();

            if (
                !$seller->exists() ||
                !$this->validProfile(
                    $seller->data(),
                    $uid,
                    'seller'
                )
            ) {
                return $this->forbidden();
            }

            $events = $firestore
                ->collection('events')
                ->where('sellerId', '=', $uid)
                ->limit(self::MAX_EVENTS + 1)
                ->documents();

            $team = [];
            $profiles = [];
            $scannedEvents = 0;
            $scannedAssignments = 0;
            $activeAssignments = 0;

            foreach ($events as $eventDocument) {
                if (!$eventDocument->exists()) {
                    continue;
                }

                $scannedEvents++;

                if ($scannedEvents > self::MAX_EVENTS) {
                    return $this->limitExceeded();
                }

                $eventId = $eventDocument->id();
                $event = $eventDocument->data();

                if (
                    !$this->validId($eventId) ||
                    !is_array($event) ||
                    ($event['sellerId'] ?? null) !== $uid
                ) {
                    continue;
                }

                $remaining = self::MAX_ASSIGNMENTS
                    - $scannedAssignments;

                $assignments = $eventDocument
                    ->reference()
                    ->collection('staffAssignments')
                    ->limit($remaining + 1)
                    ->documents();

                foreach ($assignments as $document) {
                    if (!$document->exists()) {
                        continue;
                    }

                    $scannedAssignments++;

                    if (
                        $scannedAssignments
                            > self::MAX_ASSIGNMENTS
                    ) {
                        return $this->limitExceeded();
                    }

                    $assignment = $document->data();
                    $staffId = $document->id();

                    if (
                        !$this->validAssignment(
                            $assignment,
                            $eventId,
                            $uid,
                            $staffId
                        )
                    ) {
                        continue;
                    }

                    // Evitar consultar repetidamente
                    // el perfil de una misma persona.
                    if (!array_key_exists($staffId, $profiles)) {
                        $snapshot = $users
                            ->document($staffId)
                            ->snapshot();

                        $profiles[$staffId] = $snapshot->exists()
                            ? $snapshot->data()
                            : null;
                    }

                    $staff = $profiles[$staffId];

                    if (
                        !$this->validProfile(
                            $staff,
                            $staffId,
                            'staff'
                        )
                    ) {
                        continue;
                    }

                    if (!isset($team[$staffId])) {
                        $team[$staffId] = [
                            'id' => $staffId,
                            'name' => is_string(
                                $staff['name'] ?? null
                            )
                                ? $staff['name']
                                : null,
                            'status' => 'active',
                            'events' => [],
                        ];
                    }

                    $team[$staffId]['events'][] = [
                        'eventId' => $eventId,
                        'name' => is_string(
                            $event['name'] ?? null
                        )
                            ? $event['name']
                            : null,
                        'eventStatus' => is_string(
                            $event['status'] ?? null
                        )
                            ? $event['status']
                            : null,
                        'assignmentStatus' => 'active',
                        'isAccessAllowed' => true,
                    ];

                    $activeAssignments++;
                }
            }

            // Comprobar nuevamente la autorización
            // del vendedor antes de responder.
            $current = $sellerRef->snapshot();

            if (
                !$current->exists() ||
                !$this->validProfile(
                    $current->data(),
                    $uid,
                    'seller'
                )
            ) {
                return $this->forbidden();
            }

            ksort($team, SORT_STRING);

            foreach ($team as &$member) {
                usort(
                    $member['events'],
                    static fn (array $a, array $b): int =>
                        strcmp(
                            $a['eventId'],
                            $b['eventId']
                        )
                );

                $member['eventsCount'] =
                    count($member['events']);
            }

            unset($member);

            return $this->respond([
                'message' =>
                    'Equipo autorizado consultado correctamente.',
                'sellerId' => $uid,
                'staff' => array_values($team),
                'count' => count($team),
                'activeAssignmentsCount' => $activeAssignments,
            ]);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar equipo autorizado del vendedor',
                [
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible consultar el equipo.',
            ], 500);
        }
    }

    private function validAssignment(
        mixed $assignment,
        string $eventId,
        string $sellerId,
        string $staffId
    ): bool {
        return is_array($assignment) &&
            $this->validId($staffId) &&
            ($assignment['eventId'] ?? null) === $eventId &&
            ($assignment['sellerId'] ?? null) === $sellerId &&
            ($assignment['staffId'] ?? null) === $staffId &&
            ($assignment['status'] ?? null) === 'active' &&
            $this->validId(
                $assignment['assignedBy'] ?? null
            );
    }

    private function validProfile(
        mixed $profile,
        string $uid,
        string $role
    ): bool {
        return is_array($profile) &&
            ($profile['authSubject'] ?? null) === $uid &&
            ($profile['role'] ?? null) === $role &&
            ($profile['status'] ?? null) === 'active';
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1;
    }

    private function forbidden(): JsonResponse
    {
        return $this->respond([
            'message' => 'El vendedor no está autorizado.',
        ], 403);
    }

    private function limitExceeded(): JsonResponse
    {
        return $this->respond([
            'message' =>
                'No fue posible completar la consulta dentro del límite permitido.',
        ], 503);
    }

    private function respond(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()->json($data, $status)
            ->header('Cache-Control', 'private, no-store');
    }
}