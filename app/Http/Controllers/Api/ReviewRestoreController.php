<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\AuditErrorService;
use App\Services\FirestoreTransactionService;
use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReviewRestoreController extends Controller
{
    public function restore(
        Request $request,
        string $eventId,
        string $reviewId,
        FirestoreClient $firestore,
        AuditLogger $auditLogger,
        FirestoreTransactionService $transactions
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');
        $profile = $request->attributes->get('firebase_profile');

        if (!is_string($uid) || $uid === '') {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if (
            !$this->validId($uid) ||
            $role !== 'admin' ||
            !is_array($profile) ||
            ($profile['role'] ?? null) !== 'admin' ||
            ($profile['status'] ?? null) !== 'active' ||
            ($profile['authSubject'] ?? null) !== $uid
        ) {
            return $this->respond([
                'message' =>
                    'No tienes permisos para restaurar resenas.',
            ], 403);
        }

        if (
            !$this->validId($eventId) ||
            !$this->validId($reviewId)
        ) {
            return $this->respond([
                'message' => 'La resena no existe.',
            ], 404);
        }

        if (!$this->validBody($request)) {
            return $this->respond([
                'message' =>
                    'La solicitud contiene parametros no validos.',
            ], 422);
        }

        try {
            $adminReference = $firestore
                ->collection('users')
                ->document($uid);

            $eventReference = $firestore
                ->collection('events')
                ->document($eventId);

            $reviewReference = $eventReference
                ->collection('reviews')
                ->document($reviewId);

            $auditReference = $firestore
                ->collection('audit_logs')
                ->newDocument();

            $result = $transactions->run(
                $firestore,
                function (Transaction $transaction) use (
                    $adminReference,
                    $eventReference,
                    $reviewReference,
                    $auditReference,
                    $eventId,
                    $reviewId,
                    $uid,
                    $auditLogger
                ): array {
                    // Confirmar permisos administrativos vigentes.
                    $adminSnapshot = $transaction->snapshot(
                        $adminReference
                    );

                    $admin = $adminSnapshot->exists()
                        ? $adminSnapshot->data()
                        : [];

                    if (
                        ($admin['authSubject'] ?? null) !== $uid ||
                        ($admin['role'] ?? null) !== 'admin' ||
                        ($admin['status'] ?? null) !== 'active'
                    ) {
                        return [
                            'code' => 403,
                            'message' =>
                                'Administrador no autorizado.',
                        ];
                    }

                    // Confirmar que exista el evento.
                    $eventSnapshot = $transaction->snapshot(
                        $eventReference
                    );

                    if (!$eventSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'El evento no existe.',
                        ];
                    }

                    $event = $eventSnapshot->data();

                    // Consultar la resena dentro de la transaccion.
                    $reviewSnapshot = $transaction->snapshot(
                        $reviewReference
                    );

                    if (!$reviewSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'La resena no existe.',
                        ];
                    }

                    $review = $reviewSnapshot->data();

                    if (
                        !is_array($event) ||
                        !is_array($review) ||
                        ($review['eventId'] ?? null) !== $eventId ||
                        ($review['userId'] ?? null) !== $reviewId ||
                        !$this->validId($review['sellerId'] ?? null) ||
                        ($review['sellerId'] ?? null) !==
                            ($event['sellerId'] ?? null)
                    ) {
                        return [
                            'code' => 409,
                            'message' =>
                                'Los datos de la resena son inconsistentes.',
                        ];
                    }

                    $status = $review['status'] ?? null;

                    // Impedir restauraciones duplicadas.
                    if ($status === 'published') {
                        return [
                            'code' => 409,
                            'message' =>
                                'La resena ya esta publicada.',
                        ];
                    }

                    if ($status !== 'hidden') {
                        return [
                            'code' => 422,
                            'message' =>
                                'No se permite restaurar esta resena.',
                        ];
                    }

                    // Impedir publicar contenido inconsistente.
                    $rating = $review['rating'] ?? null;
                    $comment = $review['comment'] ?? null;

                    if (
                        !is_int($rating) ||
                        $rating < 1 ||
                        $rating > 5 ||
                        !is_string($comment) ||
                        trim($comment) === ''
                    ) {
                        return [
                            'code' => 409,
                            'message' =>
                                'Los datos de la resena son inconsistentes.',
                        ];
                    }

                    // Preparar un nuevo registro de auditoria.
                    $auditData = $auditLogger->prepare(
                        'restored',
                        'reviews',
                        $eventId . ':' . $reviewId,
                        $uid,
                        'admin',
                        ['status']
                    );

                    if ($auditData === null) {
                        return [
                            'code' => 500,
                            'message' =>
                                'No fue posible preparar la auditoria.',
                        ];
                    }

                    // Restaurar exclusivamente el estado.
                    $transaction->update(
                        $reviewReference,
                        [
                            [
                                'path' => 'status',
                                'value' => 'published',
                            ],
                            [
                                'path' => 'updatedAt',
                                'value' =>
                                    FieldValue::serverTimestamp(),
                            ],
                        ]
                    );

                    // Crear una auditoria independiente.
                    // No modificar ni eliminar registros anteriores.
                    $transaction->create(
                        $auditReference,
                        $auditData
                    );

                    return [
                        'code' => 200,
                        'message' =>
                            'Resena restaurada correctamente.',
                        'review' => [
                            'id' => $reviewId,
                            'eventId' => $eventId,
                            'status' => 'published',
                        ],
                    ];
                }
            );

            $code = $result['code'] ?? 500;

            unset($result['code']);

            return $this->respond($result, $code);

        } catch (Throwable $exception) {
            (new AuditErrorService())->record(
                $firestore,
                'review_moderation',
                'reviews',
                $reviewId,
                $uid,
                'admin',
                $exception,
                $eventId
            );

            Log::error(
                'Error al restaurar resena BluePass',
                [
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible restaurar la resena.',
            ], 500);
        }
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1;
    }

    private function validBody(Request $request): bool
    {
        if (
            $request->query() !== [] ||
            $request->request->all() !== [] ||
            $request->files->count() > 0
        ) {
            return false;
        }

        $content = trim($request->getContent());

        if ($content === '') {
            return true;
        }

        if (!$request->isJson()) {
            return false;
        }

        return in_array(
            $content,
            ['{}', '[]'],
            true
        );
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