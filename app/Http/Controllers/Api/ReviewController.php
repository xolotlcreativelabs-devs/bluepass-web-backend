<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReviewEligibilityService;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReviewController extends Controller
{
    private ReviewEligibilityService $eligibilityService;

    public function __construct(
        ?ReviewEligibilityService $eligibilityService = null
    ) {
        $this->eligibilityService = $eligibilityService
            ?? new ReviewEligibilityService();
    }

    /**
     * Consultar si el comprador puede publicar o editar una resena.
     */
    public function eligibility(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        $identityError = $this->validateIdentity($request);

        if ($identityError !== null) {
            return $identityError;
        }

        if (!$this->eligibilityService->validId($id)) {
            return $this->eventNotFound();
        }

        if ($request->all() !== []) {
            return $this->invalidParameters();
        }

        $uid = $request->attributes->get('firebase_uid');

        try {
            $eventDocument = $firestore
                ->collection('events')
                ->document($id);

            $reviewDocument = $eventDocument
                ->collection('reviews')
                ->document($uid);

            // Verificar el evento antes de consultar los boletos.
            $eventSnapshot = $eventDocument->snapshot();

            if (
                !$eventSnapshot->exists() ||
                !$this->eligibilityService->isPublic(
                    $eventSnapshot->data()
                )
            ) {
                return $this->eventNotFound();
            }

            $candidates = $this->eligibilityService
                ->findCandidates(
                    $firestore,
                    $uid,
                    $id
                );

            $result = \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
                function (Transaction $transaction) use (
                    $firestore,
                    $eventDocument,
                    $reviewDocument,
                    $id,
                    $uid,
                    $candidates
                ): array {
                    $eventSnapshot = $transaction->snapshot(
                        $eventDocument
                    );

                    if (!$eventSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'El evento no existe.',
                        ];
                    }

                    $event = $eventSnapshot->data();

                    if (!$this->eligibilityService->isPublic($event)) {
                        return [
                            'code' => 404,
                            'message' => 'El evento no existe.',
                        ];
                    }

                    $reviewSnapshot = $transaction->snapshot(
                        $reviewDocument
                    );

                    $hasReview = $reviewSnapshot->exists();

                    $review = $hasReview
                        ? $reviewSnapshot->data()
                        : null;

                    // No revelar datos de una resena inconsistente.
                    if (
                        $hasReview &&
                        !$this->eligibilityService->ownsReview(
                            $review,
                            $uid,
                            $id
                        )
                    ) {
                        return [
                            'code' => 409,
                            'message' =>
                                'Los datos de la resena son inconsistentes.',
                        ];
                    }

                    if (!$this->eligibilityService->isPast($event)) {
                        return $this->eligibilityResult(
                            $id,
                            false,
                            false,
                            $hasReview,
                            'event_not_finished',
                            'El evento aun no ha finalizado.'
                        );
                    }

                    $sellerId = $event['sellerId'] ?? null;

                    if (
                        !$this->eligibilityService->validId(
                            $sellerId
                        )
                    ) {
                        return $this->eligibilityResult(
                            $id,
                            false,
                            false,
                            $hasReview,
                            'invalid_event_seller',
                            'El evento no tiene un vendedor valido.'
                        );
                    }

                    $eligible = $this->eligibilityService
                        ->hasEligiblePurchase(
                            $firestore,
                            $transaction,
                            $uid,
                            $id,
                            $sellerId,
                            $candidates
                        );

                    if (!$eligible) {
                        return $this->eligibilityResult(
                            $id,
                            false,
                            false,
                            $hasReview,
                            'no_eligible_purchase',
                            'Necesitas una compra pagada con un boleto valido para resenar este evento.'
                        );
                    }

                    return $this->eligibilityResult(
                        $id,
                        !$hasReview,
                        $hasReview,
                        $hasReview,
                        null,
                        $hasReview
                            ? 'Puedes editar tu resena.'
                            : 'Puedes publicar una resena.'
                    );
                }
            );

            $code = $result['code'];

            unset($result['code']);

            return $this->privateResponse(
                $result,
                $code
            );
        } catch (Throwable $exception) {
            Log::error('Error al consultar elegibilidad de resena', [
                'eventId' => $id,
                'exception' => get_class($exception),
            ]);

            return $this->privateResponse([
                'message' =>
                    'No fue posible consultar la elegibilidad.',
            ], 500);
        }
    }

    /**
     * Consultar la resena del comprador autenticado.
     */
    public function me(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        $identityError = $this->validateIdentity($request);

        if ($identityError !== null) {
            return $identityError;
        }

        if (!$this->eligibilityService->validId($id)) {
            return $this->eventNotFound();
        }

        if ($request->all() !== []) {
            return $this->invalidParameters();
        }

        $uid = $request->attributes->get('firebase_uid');

        try {
            $eventDocument = $firestore
                ->collection('events')
                ->document($id);

            $reviewDocument = $eventDocument
                ->collection('reviews')
                ->document($uid);

            $result = \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
                function (Transaction $transaction) use (
                    $eventDocument,
                    $reviewDocument,
                    $id,
                    $uid
                ): array {
                    $eventSnapshot = $transaction->snapshot(
                        $eventDocument
                    );

                    if (
                        !$eventSnapshot->exists() ||
                        !$this->eligibilityService->isPublic(
                            $eventSnapshot->data()
                        )
                    ) {
                        return [
                            'code' => 404,
                            'message' => 'El evento no existe.',
                        ];
                    }

                    $reviewSnapshot = $transaction->snapshot(
                        $reviewDocument
                    );

                    if (!$reviewSnapshot->exists()) {
                        return [
                            'code' => 200,
                            'message' =>
                                'Todavia no tienes una resena para este evento.',
                            'eventId' => $id,
                            'review' => null,
                        ];
                    }

                    $review = $reviewSnapshot->data();

                    if (
                        !$this->eligibilityService->ownsReview(
                            $review,
                            $uid,
                            $id
                        )
                    ) {
                        return [
                            'code' => 409,
                            'message' =>
                                'Los datos de la resena son inconsistentes.',
                        ];
                    }

                    $rating = $review['rating'] ?? null;
                    $comment = $review['comment'] ?? null;
                    $status = $review['status'] ?? null;

                    if (
                        !is_int($rating) ||
                        $rating < 1 ||
                        $rating > 5 ||
                        !is_string($comment) ||
                        trim($comment) === '' ||
                        !in_array(
                            $status,
                            ['published', 'hidden'],
                            true
                        )
                    ) {
                        return [
                            'code' => 409,
                            'message' =>
                                'Los datos de la resena son inconsistentes.',
                        ];
                    }

                    return [
                        'code' => 200,
                        'message' =>
                            'Resena propia consultada correctamente.',
                        'eventId' => $id,
                        'review' => [
                            'id' => $uid,
                            'eventId' => $id,
                            'rating' => $rating,
                            'comment' => $comment,
                            'status' => $status,
                            'createdAt' =>
                                $this->eligibilityService->formatDate(
                                    $review['createdAt'] ?? null
                                ),
                            'updatedAt' =>
                                $this->eligibilityService->formatDate(
                                    $review['updatedAt'] ?? null
                                ),
                        ],
                    ];
                }
            );

            $code = $result['code'];

            unset($result['code']);

            return $this->privateResponse(
                $result,
                $code
            );
        } catch (Throwable $exception) {
            Log::error('Error al consultar resena propia', [
                'eventId' => $id,
                'exception' => get_class($exception),
            ]);

            return $this->privateResponse([
                'message' => 'No fue posible consultar tu resena.',
            ], 500);
        }
    }

    /**
     * Publicar una resena del comprador.
     */
    public function store(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->saveReview(
            $request,
            $id,
            $firestore,
            false
        );
    }

    /**
     * Editar la resena propia.
     */
    public function update(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->saveReview(
            $request,
            $id,
            $firestore,
            true
        );
    }

    /**
     * Validar y guardar una resena.
     */
    private function saveReview(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        bool $editing
    ): JsonResponse {
        $identityError = $this->validateIdentity($request);

        if ($identityError !== null) {
            return $identityError;
        }

        $uid = $request->attributes->get('firebase_uid');

        if (
            !$this->eligibilityService->validId(
                $eventId
            )
        ) {
            return $this->eventNotFound();
        }

        $input = $request->all();

        if (
            array_diff(
                array_keys($input),
                ['rating', 'comment']
            ) ||
            !array_key_exists('rating', $input) ||
            !array_key_exists('comment', $input)
        ) {
            return $this->invalidReview();
        }

        $rating = $input['rating'];
        $comment = $input['comment'];

        if (
            !is_int($rating) ||
            $rating < 1 ||
            $rating > 5 ||
            !is_string($comment)
        ) {
            return $this->invalidReview();
        }

        $comment = trim($comment);

        $commentLength = mb_strlen(
            $comment,
            'UTF-8'
        );

        if (
            $commentLength < 10 ||
            $commentLength > 1000
        ) {
            return $this->invalidReview();
        }

        if ($request->query() !== []) {
            return $this->invalidReview();
        }

        $profile = $request->attributes->get(
            'firebase_profile'
        );

        $authorName = 'Comprador';

        if (
            is_array($profile) &&
            is_string($profile['name'] ?? null)
        ) {
            $name = trim($profile['name']);

            if ($name !== '' && mb_strlen($name) <= 150) {
                $authorName = $name;
            }
        }

        try {
            $eventDocument = $firestore
                ->collection('events')
                ->document($eventId);

            $reviewDocument = $eventDocument
                ->collection('reviews')
                ->document($uid);

            $candidates = $this->eligibilityService
                ->findCandidates(
                    $firestore,
                    $uid,
                    $eventId
                );

            $result = \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
                function (Transaction $transaction) use (
                    $firestore,
                    $eventDocument,
                    $reviewDocument,
                    $eventId,
                    $uid,
                    $rating,
                    $comment,
                    $authorName,
                    $editing,
                    $candidates
                ): array {
                    $eventSnapshot = $transaction->snapshot(
                        $eventDocument
                    );

                    if (!$eventSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'El evento no existe.',
                        ];
                    }

                    $event = $eventSnapshot->data();

                    if (
                        !$this->eligibilityService->isPublic(
                            $event
                        )
                    ) {
                        return [
                            'code' => 404,
                            'message' => 'El evento no existe.',
                        ];
                    }

                    if (
                        !$this->eligibilityService->isPast(
                            $event
                        )
                    ) {
                        return [
                            'code' => 409,
                            'message' =>
                                'El evento aun no ha finalizado.',
                        ];
                    }

                    $sellerId = $event['sellerId'] ?? null;

                    if (
                        !$this->eligibilityService->validId(
                            $sellerId
                        )
                    ) {
                        return [
                            'code' => 409,
                            'message' =>
                                'El evento no tiene un vendedor valido.',
                        ];
                    }

                    $reviewSnapshot = $transaction->snapshot(
                        $reviewDocument
                    );

                    $existing = $reviewSnapshot->exists()
                        ? $reviewSnapshot->data()
                        : null;

                    if ($editing && !is_array($existing)) {
                        return [
                            'code' => 404,
                            'message' =>
                                'No tienes una resena para editar.',
                        ];
                    }

                    if (
                        !$editing &&
                        $reviewSnapshot->exists()
                    ) {
                        return [
                            'code' => 409,
                            'message' =>
                                'Ya existe una resena para este evento.',
                        ];
                    }

                    if (
                        $editing &&
                        ($existing['userId'] ?? null) !== $uid
                    ) {
                        return [
                            'code' => 403,
                            'message' =>
                                'No puedes editar esta resena.',
                        ];
                    }

                    if (
                        $editing &&
                        ($existing['eventId'] ?? null) !== $eventId
                    ) {
                        return [
                            'code' => 409,
                            'message' =>
                                'Los datos de la resena son inconsistentes.',
                        ];
                    }

                    $eligible = $this->eligibilityService
                        ->hasEligiblePurchase(
                            $firestore,
                            $transaction,
                            $uid,
                            $eventId,
                            $sellerId,
                            $candidates
                        );

                    if (!$eligible) {
                        return [
                            'code' => 403,
                            'message' =>
                                'Necesitas una compra pagada con un boleto valido para resenar este evento.',
                        ];
                    }

                    $now = new Timestamp(
                        new DateTimeImmutable()
                    );

                    if ($editing) {
                        // Mantener el estado de moderacion.
                        $status = $existing['status']
                            ?? 'hidden';

                        $transaction->update(
                            $reviewDocument,
                            [
                                [
                                    'path' => 'rating',
                                    'value' => $rating,
                                ],
                                [
                                    'path' => 'comment',
                                    'value' => $comment,
                                ],
                                [
                                    'path' => 'updatedAt',
                                    'value' => $now,
                                ],
                            ]
                        );

                        return [
                            'code' => 200,
                            'message' =>
                                'Resena actualizada correctamente.',
                            'review' => [
                                'id' => $uid,
                                'eventId' => $eventId,
                                'rating' => $rating,
                                'comment' => $comment,
                                'status' => $status,
                            ],
                        ];
                    }

                    $transaction->create(
                        $reviewDocument,
                        [
                            'eventId' => $eventId,
                            'userId' => $uid,
                            'sellerId' => $sellerId,
                            'authorName' => $authorName,
                            'rating' => $rating,
                            'comment' => $comment,
                            'status' => 'published',
                            'createdAt' => $now,
                            'updatedAt' => $now,
                        ]
                    );

                    \App\Services\SellerNotificationService::reviewPublished(
                        $firestore,
                        $transaction,
                        $eventId,
                        $event,
                        $uid,
                        $rating,
                        $now
                    );

                    return [
                        'code' => 201,
                        'message' =>
                            'Resena publicada correctamente.',
                        'review' => [
                            'id' => $uid,
                            'eventId' => $eventId,
                            'rating' => $rating,
                            'comment' => $comment,
                            'status' => 'published',
                        ],
                    ];
                }
            );

            $code = $result['code'];

            unset($result['code']);

            return $this->privateResponse(
                $result,
                $code
            );
        } catch (Throwable $exception) {
            Log::error('Error al guardar resena BluePass', [
                'eventId' => $eventId,
                'exception' => get_class($exception),
            ]);

            return $this->privateResponse([
                'message' => 'No fue posible guardar la resena.',
            ], 500);
        }
    }

    /**
     * Validar la identidad del comprador autenticado.
     */
    private function validateIdentity(
        Request $request
    ): ?JsonResponse {
        $uid = $request->attributes->get(
            'firebase_uid'
        );

        $role = $request->attributes->get(
            'firebase_role'
        );

        if (!is_string($uid) || $uid === '') {
            return $this->privateResponse([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if ($role !== 'customer') {
            return $this->privateResponse([
                'message' =>
                    'No tienes permisos para publicar resenas.',
            ], 403);
        }

        if (!$this->eligibilityService->validId($uid)) {
            return $this->privateResponse([
                'message' =>
                    'La identidad del comprador no es valida.',
            ], 403);
        }

        return null;
    }

    /**
     * Preparar el resultado de elegibilidad.
     */
    private function eligibilityResult(
        string $eventId,
        bool $canCreate,
        bool $canEdit,
        bool $hasReview,
        ?string $reason,
        string $message
    ): array {
        return [
            'code' => 200,
            'message' => $message,
            'eventId' => $eventId,
            'eligibility' => [
                'canCreate' => $canCreate,
                'canEdit' => $canEdit,
                'hasReview' => $hasReview,
                'reason' => $reason,
            ],
        ];
    }

    /**
     * Evitar almacenar respuestas privadas en cache.
     */
    private function privateResponse(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()->json(
            $data,
            $status
        )->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    private function eventNotFound(): JsonResponse
    {
        return $this->privateResponse([
            'message' => 'El evento no existe.',
        ], 404);
    }

    private function invalidReview(): JsonResponse
    {
        return $this->privateResponse([
            'message' =>
                'La calificacion o el comentario no son validos.',
        ], 422);
    }

    private function invalidParameters(): JsonResponse
    {
        return $this->privateResponse([
            'message' =>
                'Los parametros de consulta no son validos.',
        ], 422);
    }
}