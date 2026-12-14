<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use OverflowException;
use Throwable;

class AdminEventActivityController extends Controller
{
    private const MAX_RECORDS = 2000;

    public function index(
        Request $request,
        string $eventId,
        FirestoreClient $firestore
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!$this->validId($uid)) {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if ($role !== 'admin') {
            return $this->respond([
                'message' => 'No tienes permisos.',
            ], 403);
        }

        if (!$this->validId($eventId)) {
            return $this->respond([
                'message' => 'Identificador de evento invalido.',
            ], 422);
        }

        $allowed = [
            'page',
            'perPage',
            'action',
            'result',
            'from',
            'to',
        ];

        if (
            array_diff(
                array_keys($request->query()),
                $allowed
            ) !== []
        ) {
            return $this->respond([
                'message' => 'Parametros no permitidos.',
            ], 422);
        }

        $validator = Validator::make(
            $request->query(),
            [
                'page' => 'sometimes|integer|min:1|max:2000',
                'perPage' => 'sometimes|integer|min:1|max:100',
                'action' => [
                    'sometimes',
                    'string',
                    'regex:/\A[a-z_]{1,80}\z/',
                ],
                'result' => [
                    'sometimes',
                    'string',
                    'in:success,error,accepted,used,cancelled,invalid,wrong_event',
                ],
                'from' => 'sometimes|date_format:Y-m-d',
                'to' => 'sometimes|date_format:Y-m-d',
            ]
        );

        if ($validator->fails()) {
            return $this->respond([
                'message' => 'Filtros invalidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $filters = $validator->validated();

        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['perPage'] ?? 20);

        $timezone = new DateTimeZone('UTC');

        $from = isset($filters['from'])
            ? new DateTimeImmutable(
                $filters['from'] . ' 00:00:00',
                $timezone
            )
            : null;

        $to = isset($filters['to'])
            ? new DateTimeImmutable(
                $filters['to'] . ' 23:59:59.999999',
                $timezone
            )
            : null;

        if ($from !== null && $to !== null && $from > $to) {
            return $this->respond([
                'message' => 'El periodo de consulta no es valido.',
            ], 422);
        }

        try {
            // Confirmar permisos administrativos vigentes.
            $adminSnapshot = $firestore
                ->collection('users')
                ->document($uid)
                ->snapshot();

            $admin = $adminSnapshot->exists()
                ? $adminSnapshot->data()
                : [];

            if (
                ($admin['authSubject'] ?? null) !== $uid ||
                ($admin['role'] ?? null) !== 'admin' ||
                ($admin['status'] ?? null) !== 'active'
            ) {
                return $this->respond([
                    'message' => 'Administrador no autorizado.',
                ], 403);
            }

            $eventSnapshot = $firestore
                ->collection('events')
                ->document($eventId)
                ->snapshot();

            if (!$eventSnapshot->exists()) {
                return $this->respond([
                    'message' => 'El evento no existe.',
                ], 404);
            }

            $auditCollection = $firestore
                ->collection('audit_logs');

            $queries = [
                $auditCollection
                    ->where('eventId', '=', $eventId),

                $auditCollection
                    ->where('resourceId', '=', $eventId),

                $auditCollection
                    ->where('resourceId', '>=', $eventId . ':')
                    ->where('resourceId', '<', $eventId . ';'),
            ];

            $audits = [];

            foreach ($queries as $query) {
                foreach (
                    $query
                        ->limit(self::MAX_RECORDS + 1)
                        ->documents() as $document
                ) {
                    if (!$document->exists()) {
                        continue;
                    }

                    $data = $document->data();

                    if (!$this->belongsToEvent($data, $eventId)) {
                        continue;
                    }

                    $audits[$document->id()] = $data;

                    if (count($audits) > self::MAX_RECORDS) {
                        throw new OverflowException();
                    }
                }
            }

            $scans = [];
            $linkedAudits = [];

            $scanDocuments = $firestore
                ->collection('ticket_scans')
                ->where('eventId', '=', $eventId)
                ->limit(self::MAX_RECORDS + 1)
                ->documents();

            foreach ($scanDocuments as $document) {
                if (!$document->exists()) {
                    continue;
                }

                $data = $document->data();

                $auditId = $data['auditLogId'] ?? null;

                if (
                    ($data['result'] ?? null) === 'accepted' &&
                    is_string($auditId) &&
                    isset($audits[$auditId])
                ) {
                    $audit = $audits[$auditId];

                    if (
                        ($audit['action'] ?? null) ===
                            'access_confirmed' &&
                        ($audit['resourceType'] ?? null) ===
                            'tickets' &&
                        ($audit['resourceId'] ?? null) ===
                            ($data['ticketId'] ?? null) &&
                        ($audit['actorId'] ?? null) ===
                            ($data['staffId'] ?? null) &&
                        ($audit['eventId'] ?? null) === $eventId
                    ) {
                        $linkedAudits[$auditId] = true;
                    }
                }

                $scans[] = $this->normalizeScan(
                    $document->id(),
                    $data,
                    $eventId
                );

                if (count($scans) > self::MAX_RECORDS) {
                    throw new OverflowException();
                }
            }

            $activity = $scans;

            foreach ($audits as $id => $data) {
                // No mostrar dos veces el mismo acceso.
                if (isset($linkedAudits[$id])) {
                    continue;
                }

                $activity[] = $this->normalizeAudit(
                    $id,
                    $data,
                    $eventId
                );
            }

            if (count($activity) > self::MAX_RECORDS) {
                throw new OverflowException();
            }

            // Aplicar filtros sin modificar documentos.
            $activity = array_values(
                array_filter(
                    $activity,
                    function (array $item) use (
                        $filters,
                        $from,
                        $to
                    ): bool {
                        if (
                            isset($filters['action']) &&
                            $item['action'] !== $filters['action']
                        ) {
                            return false;
                        }

                        if (
                            isset($filters['result']) &&
                            $item['result'] !== $filters['result']
                        ) {
                            return false;
                        }

                        if (
                            ($from !== null || $to !== null) &&
                            $item['createdAt'] === null
                        ) {
                            return false;
                        }

                        if ($item['createdAt'] !== null) {
                            $date = new DateTimeImmutable(
                                $item['createdAt']
                            );

                            if ($from !== null && $date < $from) {
                                return false;
                            }

                            if ($to !== null && $date > $to) {
                                return false;
                            }
                        }

                        return true;
                    }
                )
            );

            // Ordenamiento descendente y estable.
            usort(
                $activity,
                static function (array $a, array $b): int {
                    return strcmp(
                        $b['createdAt'] ?? '',
                        $a['createdAt'] ?? ''
                    ) ?: strcmp(
                        $a['source'] . ':' . $a['id'],
                        $b['source'] . ':' . $b['id']
                    );
                }
            );

            $total = count($activity);

            $lastPage = max(
                1,
                (int) ceil($total / $perPage)
            );

            $items = array_slice(
                $activity,
                ($page - 1) * $perPage,
                $perPage
            );

            return $this->respond([
                'message' => 'Actividad consultada correctamente.',
                'eventId' => $eventId,
                'activity' => $items,
                'pagination' => [
                    'page' => $page,
                    'perPage' => $perPage,
                    'total' => $total,
                    'lastPage' => $lastPage,
                    'hasNextPage' => $page < $lastPage,
                    'hasPreviousPage' => $page > 1,
                ],
                'filters' => $filters,
                'timezone' => 'UTC',
            ], 200);

        } catch (OverflowException $exception) {
            return $this->respond([
                'message' =>
                    'La actividad supera el limite de consulta.',
            ], 503);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar actividad administrativa',
                [
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible consultar la actividad.',
            ], 500);
        }
    }

    private function belongsToEvent(
        array $data,
        string $eventId
    ): bool {
        if (isset($data['eventId'])) {
            return $data['eventId'] === $eventId;
        }

        $resourceType = $data['resourceType'] ?? null;
        $resourceId = $data['resourceId'] ?? null;

        if (!is_string($resourceId)) {
            return false;
        }

        if ($resourceType === 'events') {
            return $resourceId === $eventId;
        }

        return in_array(
            $resourceType,
            ['reviews', 'staffAssignments'],
            true
        ) && str_starts_with(
            $resourceId,
            $eventId . ':'
        );
    }

    private function normalizeAudit(
        string $id,
        array $data,
        string $eventId
    ): array {
        return [
            'id' => $this->safeId($id),
            'source' => 'audit_logs',
            'eventId' => $eventId,
            'action' => $this->safeAction(
                $data['action'] ?? null
            ),
            'resourceType' => $this->safeResource(
                $data['resourceType'] ?? null
            ),
            'resourceId' => $this->safeId(
                $data['resourceId'] ?? null,
                true
            ),
            'actorId' => $this->safeId(
                $data['actorId'] ?? null
            ),
            'actorRole' => $this->safeRole(
                $data['actorRole'] ?? null
            ),
            'result' => $this->safeResult(
                $data['result'] ?? 'unknown'
            ),
            'reason' => null,
            'createdAt' => $this->formatDate(
                $data['createdAt'] ?? null
            ),
        ];
    }

    private function normalizeScan(
        string $id,
        array $data,
        string $eventId
    ): array {
        $reason = $data['reason'] ?? null;

        $allowedReasons = [
            'ACCESS_GRANTED',
            'ALREADY_USED',
            'TICKET_CANCELLED',
            'WRONG_EVENT',
            'INVALID_QR',
            'TICKET_NOT_FOUND',
            'INVALID_TICKET_STATUS',
            'EVENT_UNAVAILABLE',
            'ACCESS_NOT_STARTED',
            'ACCESS_EXPIRED',
            'ORDER_NOT_ELIGIBLE',
            'INCONSISTENT_TICKET',
        ];

        return [
            'id' => $this->safeId($id),
            'source' => 'ticket_scans',
            'eventId' => $eventId,
            'action' => 'qr_validation',
            'resourceType' => 'tickets',
            'resourceId' => $this->safeId(
                $data['ticketId'] ?? null
            ),
            'actorId' => $this->safeId(
                $data['staffId'] ?? null
            ),
            'actorRole' => 'staff',
            'result' => $this->safeResult(
                $data['result'] ?? null
            ),
            'reason' => in_array(
                $reason,
                $allowedReasons,
                true
            ) ? $reason : null,
            'auditLogId' => $this->safeId(
                $data['auditLogId'] ?? null
            ),
            'createdAt' => $this->formatDate(
                $data['scannedAt'] ?? null
            ),
        ];
    }

    private function safeAction(mixed $value): string
    {
        $allowed = [
            'created',
            'updated',
            'published',
            'unpublished',
            'cancelled',
            'hidden',
            'restored',
            'revoked',
            'reactivated',
            'issued',
            'access_confirmed',
            'presential_settings_updated',
            'presential_permission_updated',
            'presential_payment_confirmed',
            'presential_purchase_claimed',
            'presential_pdf_authorized',
            'account_registration',
            'account_deletion',
            'event_management',
            'news_management',
            'review_moderation',
            'payment_processing',
            'refund_processing',
            'qr_validation',
            'access_counts',
            'support_management',
            'audit_query',
        ];

        return in_array($value, $allowed, true)
            ? $value
            : 'unknown';
    }

    private function safeResource(mixed $value): ?string
    {
        return in_array(
            $value,
            [
                'events',
                'news',
                'reviews',
                'users',
                'staffAssignments',
                'sellerProfiles',
                'orders',
                'tickets',
                'payments',
                'refunds',
                'support_requests',
                'audit_logs',
            ],
            true
        ) ? $value : null;
    }

    private function safeRole(mixed $value): ?string
    {
        return in_array(
            $value,
            ['customer', 'seller', 'staff', 'admin', 'system'],
            true
        ) ? $value : null;
    }

    private function safeResult(mixed $value): string
    {
        return in_array(
            $value,
            [
                'success',
                'error',
                'accepted',
                'used',
                'cancelled',
                'invalid',
                'wrong_event',
            ],
            true
        ) ? $value : 'unknown';
    }

    private function safeId(
        mixed $value,
        bool $compound = false
    ): ?string {
        if ($this->validId($value)) {
            return $value;
        }

        if (
            $compound &&
            is_string($value) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}:[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1
        ) {
            return $value;
        }

        return null;
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1;
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        if (!$value instanceof DateTimeInterface) {
            return null;
        }

        return DateTimeImmutable::createFromInterface($value)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.u\Z');
    }

    private function respond(
        array $data,
        int $status
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header('Cache-Control', 'private, no-store')
            ->header('Pragma', 'no-cache')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}