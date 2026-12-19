<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FirestoreProtectedTransactionRunner;
use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdminNotificationController extends Controller
{
    private const PAGE_LIMIT = 20;

    private function inbox(
        FirestoreClient $firestore,
        string $uid
    ) {
        return $firestore
            ->collection('admin_notifications')
            ->document($uid)
            ->collection('items');
    }

    private function validId(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) === 1;
    }

    public function index(
        Request $request,
        FirestoreClient $firestore
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!$this->validId($uid)) {
            return $this->error('Debes iniciar sesion.', 401);
        }

        if ($role !== 'admin') {
            return $this->error('Acceso no autorizado.', 403);
        }

        foreach (array_keys($request->query()) as $key) {
            if ($key !== 'cursor') {
                return $this->error('Parametros no permitidos.', 422);
            }
        }

        $cursor = $request->query('cursor');

        if ($cursor !== null && !$this->validId($cursor)) {
            return $this->error('Cursor no valido.', 422);
        }

        try {
            $inbox = $this->inbox($firestore, $uid);

            $query = $inbox->orderBy('createdAt', 'DESC');

            if ($cursor !== null) {
                $snapshot = $inbox->document($cursor)->snapshot();

                if (!$snapshot->exists()) {
                    return $this->error('Cursor no disponible.', 422);
                }

                $query = $query->startAfter($snapshot);
            }

            $documents = $query
                ->limit(self::PAGE_LIMIT + 1)
                ->documents();

            $notifications = [];

            foreach ($documents as $document) {
                if (!$document->exists()) {
                    continue;
                }

                $data = $document->data();

                $notifications[] = [
                    'id' => $document->id(),
                    'type' => $data['type'] ?? 'system',
                    'title' => $data['title'] ?? '',
                    'titleEn' => $data['titleEn'] ?? null,
                    'message' => $data['message'] ?? '',
                    'messageEn' => $data['messageEn'] ?? null,
                    'status' => $data['status'] ?? 'read',
                    'createdAt' => $this->formatDate(
                        $data['createdAt'] ?? null
                    ),
                    'readAt' => $this->formatDate(
                        $data['readAt'] ?? null
                    ),
                ];
            }

            $hasMore = count($notifications) > self::PAGE_LIMIT;

            $notifications = array_slice(
                $notifications,
                0,
                self::PAGE_LIMIT
            );

            // Limitar el conteo para evitar lecturas ilimitadas.
            $unreadCount = 0;

            $unread = $inbox
                ->where('status', '=', 'unread')
                ->limit(100)
                ->documents();

            foreach ($unread as $document) {
                if ($document->exists()) {
                    $unreadCount++;
                }
            }

            $last = end($notifications);

            return $this->respond([
                'notifications' => $notifications,
                'unreadCount' => $unreadCount,
                'hasMore' => $hasMore,
                'nextCursor' => $hasMore && $last
                    ? $last['id']
                    : null,
            ]);

        } catch (Throwable $exception) {
            Log::error('Error al consultar notificaciones del administrador', [
                'exception' => get_class($exception),
            ]);

            return $this->error(
                'No fue posible consultar las notificaciones.',
                500
            );
        }
    }

    public function markRead(
        Request $request,
        FirestoreClient $firestore,
        string $notificationId
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!$this->validId($uid)) {
            return $this->error('Debes iniciar sesion.', 401);
        }

        if ($role !== 'admin') {
            return $this->error('Acceso no autorizado.', 403);
        }

        if (!$this->validId($notificationId)) {
            return $this->error('Notificacion no encontrada.', 404);
        }

        if ($request->all() !== []) {
            return $this->error('Parametros no permitidos.', 422);
        }

        try {
            $document = $this->inbox($firestore, $uid)
                ->document($notificationId);

            $result = FirestoreProtectedTransactionRunner::run(
                $firestore,
                function ($transaction) use (
                    $document,
                    $notificationId
                ): ?array {
                    $snapshot = $transaction->snapshot($document);

                    if (!$snapshot->exists()) {
                        return null;
                    }

                    $data = $snapshot->data();

                    if (!in_array(
                        $data['status'] ?? null,
                        ['read', 'unread'],
                        true
                    )) {
                        return null;
                    }

                    if ($data['status'] === 'read') {
                        return [
                            'id' => $notificationId,
                            'status' => 'read',
                            'readAt' => $this->formatDate(
                                $data['readAt'] ?? null
                            ),
                        ];
                    }

                    $timestamp = new Timestamp(
                        new DateTimeImmutable()
                    );

                    $transaction->update($document, [
                        ['path' => 'status', 'value' => 'read'],
                        ['path' => 'readAt', 'value' => $timestamp],
                    ]);

                    return [
                        'id' => $notificationId,
                        'status' => 'read',
                        'readAt' => $this->formatDate($timestamp),
                    ];
                }
            );

            if ($result === null) {
                return $this->error(
                    'Notificacion no encontrada.',
                    404
                );
            }

            return $this->respond([
                'notification' => $result,
            ]);

        } catch (Throwable $exception) {
            Log::error('Error al actualizar notificacion del administrador', [
                'exception' => get_class($exception),
            ]);

            return $this->error(
                'No fue posible actualizar la notificacion.',
                500
            );
        }
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? $value->format(DateTimeInterface::ATOM)
            : null;
    }

    private function error(
        string $message,
        int $status
    ): JsonResponse {
        return $this->respond([
            'message' => $message,
        ], $status);
    }

    private function respond(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()->json($data, $status)
            ->header(
                'Cache-Control',
                'private, no-store, no-cache, must-revalidate'
            )
            ->header('Pragma', 'no-cache')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}