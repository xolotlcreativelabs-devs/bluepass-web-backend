<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class PublicSellerProfileController extends Controller
{
    private const MAX_EVENTS = 500;

    private const MAX_REVIEWS = 10000;

    public function show(
        Request $request,
        string $sellerId,
        FirestoreClient $firestore
    ): JsonResponse {
        if (!$this->validId($sellerId)) {
            return $this->notFound();
        }

        $params = $request->query();

        if (
            array_diff(
                array_keys($params),
                ['page', 'perPage']
            ) ||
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
            ) ||
            $request->request->all() !== [] ||
            $request->allFiles() !== []
        ) {
            return $this->invalidParameters();
        }

        $page = $params['page'] ?? '1';
        $perPage = $params['perPage'] ?? '20';

        if (
            !is_string($page) ||
            !is_string($perPage) ||
            preg_match('/^[1-9][0-9]{0,4}$/D', $page) !== 1 ||
            preg_match('/^[1-9][0-9]?$/D', $perPage) !== 1 ||
            (int) $page > 10000 ||
            (int) $perPage > 50
        ) {
            return $this->invalidParameters();
        }

        $page = (int) $page;
        $perPage = (int) $perPage;

        try {
            $sellerRef = $firestore
                ->collection('users')
                ->document($sellerId);

            $sellerSnapshot = $sellerRef->snapshot();

            if (!$sellerSnapshot->exists()) {
                return $this->notFound();
            }

            $seller = $sellerSnapshot->data();

            if (!$this->validSeller($seller, $sellerId)) {
                return $this->notFound();
            }

            $documents = $firestore
                ->collection('events')
                ->where('sellerId', '=', $sellerId)
                ->limit(self::MAX_EVENTS + 1)
                ->documents();

            $events = [];
            $scannedEvents = 0;
            $scannedReviews = 0;
            $ratingSum = 0;
            $reviewCount = 0;
            $now = new DateTimeImmutable();

            foreach ($documents as $document) {
                if (!$document->exists()) {
                    continue;
                }

                $scannedEvents++;

                if ($scannedEvents > self::MAX_EVENTS) {
                    return $this->limitExceeded();
                }

                $event = $document->data();
                $eventId = $document->id();

                if (
                    !$this->validId($eventId) ||
                    !$this->isPublicEvent($event, $sellerId)
                ) {
                    continue;
                }

                $events[] = $this->formatEvent(
                    $eventId,
                    $event
                );

                // Solo los eventos finalizados pueden
                // aportar reseñas públicas.
                if (!$this->isPast($event, $now)) {
                    continue;
                }

                $remaining = self::MAX_REVIEWS
                    - $scannedReviews;

                $reviews = $document
                    ->reference()
                    ->collection('reviews')
                    ->limit($remaining + 1)
                    ->documents();

                foreach ($reviews as $reviewDocument) {
                    if (!$reviewDocument->exists()) {
                        continue;
                    }

                    $scannedReviews++;

                    if ($scannedReviews > self::MAX_REVIEWS) {
                        return $this->limitExceeded();
                    }

                    $review = $reviewDocument->data();

                    if (
                        !$this->validReview(
                            $review,
                            $eventId,
                            $sellerId,
                            $reviewDocument->id()
                        )
                    ) {
                        continue;
                    }

                    $ratingSum += $review['rating'];
                    $reviewCount++;
                }
            }

            // Mantener un orden estable para la paginación.
            usort(
                $events,
                static fn (array $a, array $b): int =>
                    strcmp($a['id'], $b['id'])
            );

            // Verificar nuevamente el estado del vendedor.
            $current = $sellerRef->snapshot();

            if (
                !$current->exists() ||
                !$this->validSeller(
                    $current->data(),
                    $sellerId
                )
            ) {
                return $this->notFound();
            }

            $seller = $current->data();

            $total = count($events);
            $offset = ($page - 1) * $perPage;

            return $this->respond([
                'message' =>
                    'Perfil público consultado correctamente.',

                'seller' => [
                    'id' => $sellerId,
                    'name' => trim($seller['name']),
                    'publishedEventsCount' => $total,
                    'averageRating' => $reviewCount > 0
                        ? round($ratingSum / $reviewCount, 2)
                        : null,
                    'reviewsCount' => $reviewCount,
                ],

                'events' => array_slice(
                    $events,
                    $offset,
                    $perPage
                ),

                'pagination' => [
                    'page' => $page,
                    'perPage' => $perPage,
                    'total' => $total,
                    'hasNextPage' =>
                        $offset + $perPage < $total,
                ],
            ]);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar perfil público del vendedor',
                [
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible consultar el vendedor.',
            ], 500);
        }
    }

    private function validSeller(
        mixed $data,
        string $sellerId
    ): bool {
        return is_array($data) &&
            ($data['authSubject'] ?? null) === $sellerId &&
            ($data['role'] ?? null) === 'seller' &&
            ($data['status'] ?? null) === 'active' &&
            is_string($data['name'] ?? null) &&
            mb_strlen(trim($data['name'])) >= 2 &&
            mb_strlen(trim($data['name'])) <= 100;
    }

    private function isPublicEvent(
        mixed $event,
        string $sellerId
    ): bool {
        return is_array($event) &&
            ($event['sellerId'] ?? null) === $sellerId &&
            ($event['status'] ?? null) === 'published' &&
            ($event['visibility'] ?? 'public') === 'public' &&
            ($event['isPrivate'] ?? false) === false;
    }

    private function validReview(
        mixed $review,
        string $eventId,
        string $sellerId,
        string $reviewId
    ): bool {
        return is_array($review) &&
            $this->validId($reviewId) &&
            ($review['eventId'] ?? null) === $eventId &&
            ($review['sellerId'] ?? null) === $sellerId &&
            ($review['userId'] ?? null) === $reviewId &&
            ($review['status'] ?? null) === 'published' &&
            is_int($review['rating'] ?? null) &&
            $review['rating'] >= 1 &&
            $review['rating'] <= 5 &&
            is_string($review['comment'] ?? null) &&
            trim($review['comment']) !== '';
    }

    private function isPast(
        array $event,
        DateTimeImmutable $now
    ): bool {
        $start = $this->readDate($event['date'] ?? null);
        $end = $this->readDate($event['endAt'] ?? null);

        return $start !== null &&
            $end !== null &&
            $end > $start &&
            $now >= $end;
    }

    private function formatEvent(
        string $id,
        array $event
    ): array {
        return [
            'id' => $id,
            'name' => $this->textValue($event['name'] ?? null),
            'description' =>
                $this->textValue($event['description'] ?? null),
            'category' =>
                $this->textValue($event['category'] ?? null),
            'venue' =>
                $this->textValue($event['venue'] ?? null),
            'timezone' =>
                $this->textValue($event['timezone'] ?? null),
            'date' => $this->formatDate($event['date'] ?? null),
            'endAt' => $this->formatDate($event['endAt'] ?? null),
            'imageUrl' => $this->resolveImageUrl($id, $event),
            'status' => 'published',
        ];
    }

    private function resolveImageUrl(
        string $id,
        array $event
    ): ?string {
        $path = $event['imagePath'] ?? null;
        $mimeType = $event['imageMimeType'] ?? null;

        $prefix = 'events/' . $id . '/cover/';

        if (
            is_string($path) &&
            str_starts_with($path, $prefix) &&
            preg_match(
                '/^[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)$/D',
                substr($path, strlen($prefix))
            ) === 1 &&
            in_array(
                $mimeType,
                ['image/jpeg', 'image/png', 'image/webp'],
                true
            )
        ) {
            return '/api/events/' . $id
                . '/public-images/cover';
        }

        $url = $event['imageUrl'] ?? null;

        if (
            is_string($url) &&
            filter_var($url, FILTER_VALIDATE_URL) !== false &&
            strtolower(
                (string) parse_url($url, PHP_URL_SCHEME)
            ) === 'https'
        ) {
            return $url;
        }

        return null;
    }

    private function textValue(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function readDate(
        mixed $value
    ): ?DateTimeImmutable {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : null;
    }

    private function formatDate(mixed $value): ?string
    {
        return $this->readDate($value)
            ?->format(DateTimeInterface::ATOM);
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1;
    }

    private function notFound(): JsonResponse
    {
        return $this->respond([
            'message' => 'El vendedor no existe.',
        ], 404);
    }

    private function invalidParameters(): JsonResponse
    {
        return $this->respond([
            'message' => 'Los parámetros no son válidos.',
        ], 422);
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
            ->header('Cache-Control', 'no-store');
    }
}