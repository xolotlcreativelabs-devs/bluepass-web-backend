<?php

namespace App\Services;

use DateTimeImmutable;
use Google\Cloud\Firestore\FirestoreClient;
use RuntimeException;
use Throwable;

class AdminReviewService
{
    private const MAX_REVIEWS = 10000;

    private array $eventCache = [];

    private array $userCache = [];

    public function __construct(
        private FirestoreClient $firestore,
        private ReviewEligibilityService $eligibility
    ) {
    }

    public function directory(array $filters): array
    {
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['perPage'] ?? 15);

        $sortBy = $filters['sortBy'] ?? 'createdAt';

        $sortOrder = $filters['sortOrder'] ?? 'desc';

        $status = $filters['status'] ?? 'all';

        $search = mb_strtolower(
            trim($filters['search'] ?? '')
        );

        $documents = $this->firestore
            ->collectionGroup('reviews')
            ->limit(self::MAX_REVIEWS + 1)
            ->documents();

        $reviews = [];

        $indicators = [
            'total' => 0,
            'published' => 0,
            'hidden' => 0,
            'averageRating' => null,
        ];

        $ratingSum = 0;
        $scanned = 0;

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            $scanned++;

            if ($scanned > self::MAX_REVIEWS) {
                throw new RuntimeException(
                    'Review directory scan limit exceeded.'
                );
            }

            $data = $document->data();

            if (!is_array($data)) {
                continue;
            }

            $eventId = $data['eventId'] ?? null;

            $reviewId = $document->id();

            if (
                !$this->eligibility->validId($eventId) ||
                !$this->eligibility->validId($reviewId)
            ) {
                continue;
            }

            $expectedPath =
                'events/' . $eventId .
                '/reviews/' . $reviewId;

            if (
                $document->reference()->path()
                    !== $expectedPath
            ) {
                continue;
            }

            if (!$this->validReview(
                $eventId,
                $reviewId,
                $data
            )) {
                continue;
            }

            $event = $this->getEvent($eventId);

            if ($event === null) {
                continue;
            }

            $indicators['total']++;

            $indicators[$data['status']]++;

            $ratingSum += $data['rating'];

            if (
                $status !== 'all' &&
                $data['status'] !== $status
            ) {
                continue;
            }

            if (
                isset($filters['eventId']) &&
                $eventId !== $filters['eventId']
            ) {
                continue;
            }

            if (
                isset($filters['sellerId']) &&
                $data['sellerId'] !== $filters['sellerId']
            ) {
                continue;
            }

            if (
                isset($filters['rating']) &&
                $data['rating'] !== (int) $filters['rating']
            ) {
                continue;
            }

            $review = $this->formatReview(
                $eventId,
                $reviewId,
                $data,
                $event
            );

            if (
                $search !== '' &&
                !$this->matchesSearch($review, $search)
            ) {
                continue;
            }

            $reviews[] = $review;
        }

        if ($indicators['total'] > 0) {
            $indicators['averageRating'] = round(
                $ratingSum / $indicators['total'],
                2
            );
        }

        usort(
            $reviews,
            function (array $a, array $b) use (
                $sortBy,
                $sortOrder
            ): int {
                $left = $a[$sortBy] ?? null;
                $right = $b[$sortBy] ?? null;

                if ($left === null && $right !== null) {
                    return 1;
                }

                if ($right === null && $left !== null) {
                    return -1;
                }

                if ($sortBy === 'rating') {
                    $comparison = $left <=> $right;

                } elseif (
                    in_array(
                        $sortBy,
                        ['createdAt', 'updatedAt'],
                        true
                    )
                ) {
                    $comparison = $this->compareDates(
                        $left,
                        $right
                    );

                } else {
                    $comparison = strcmp(
                        mb_strtolower((string) $left),
                        mb_strtolower((string) $right)
                    );
                }

                if ($comparison === 0) {
                    return strcmp(
                        $a['eventId'] . ':' . $a['id'],
                        $b['eventId'] . ':' . $b['id']
                    );
                }

                return $sortOrder === 'asc'
                    ? $comparison
                    : -$comparison;
            }
        );

        $total = count($reviews);

        $lastPage = max(
            1,
            (int) ceil($total / $perPage)
        );

        $items = array_slice(
            $reviews,
            ($page - 1) * $perPage,
            $perPage
        );

        // Consultar la ultima moderacion de ambos estados.
        foreach ($items as &$item) {
            $history = $this->moderationHistory(
                $item['eventId'],
                $item['id']
            );

            $item['moderation'] = $history[0] ?? null;
        }

        unset($item);

        return [
            'reviews' => $items,
            'indicators' => $indicators,

            'pagination' => [
                'page' => $page,
                'perPage' => $perPage,
                'total' => $total,
                'lastPage' => $lastPage,
                'totalPages' => $lastPage,
                'hasNextPage' => $page < $lastPage,
                'hasPreviousPage' => $page > 1,
            ],
        ];
    }

    public function detail(
        string $eventId,
        string $reviewId
    ): ?array {
        if (
            !$this->eligibility->validId($eventId) ||
            !$this->eligibility->validId($reviewId)
        ) {
            return null;
        }

        $event = $this->getEvent($eventId);

        if ($event === null) {
            return null;
        }

        $document = $this->firestore
            ->collection('events')
            ->document($eventId)
            ->collection('reviews')
            ->document($reviewId)
            ->snapshot();

        if (!$document->exists()) {
            return null;
        }

        $data = $document->data();

        if (
            !is_array($data) ||
            !$this->validReview(
                $eventId,
                $reviewId,
                $data
            )
        ) {
            return null;
        }

        $review = $this->formatReview(
            $eventId,
            $reviewId,
            $data,
            $event
        );

        $history = $this->moderationHistory(
            $eventId,
            $reviewId
        );

        $review['moderation'] = $history[0] ?? null;

        return [
            'review' => $review,
            'moderationHistory' => $history,
        ];
    }

    private function validReview(
        string $eventId,
        string $reviewId,
        array $data
    ): bool {
        $rating = $data['rating'] ?? null;

        return
            ($data['eventId'] ?? null) === $eventId &&
            ($data['userId'] ?? null) === $reviewId &&
            $this->eligibility->validId(
                $data['sellerId'] ?? null
            ) &&
            is_int($rating) &&
            $rating >= 1 &&
            $rating <= 5 &&
            is_string($data['comment'] ?? null) &&
            trim($data['comment']) !== '' &&
            in_array(
                $data['status'] ?? null,
                ['published', 'hidden'],
                true
            );
    }

    private function formatReview(
        string $eventId,
        string $reviewId,
        array $data,
        array $event
    ): array {
        $sellerId = $data['sellerId'];

        $seller = $this->getUser($sellerId);

        $buyer = $this->getUser($reviewId);

        $buyerName = $this->cleanName(
            $buyer['name'] ?? null
        ) ?? $this->cleanName(
            $data['authorName'] ?? null
        ) ?? 'Comprador';

        return [
            'id' => $reviewId,

            'eventId' => $eventId,

            'eventName' => $this->cleanName(
                $event['name'] ?? null
            ),

            'sellerId' => $sellerId,

            'sellerName' => $this->cleanName(
                $seller['name'] ?? null
            ),

            'buyerId' => $reviewId,

            'userId' => $reviewId,

            'buyerName' => $buyerName,

            'authorName' => $buyerName,

            'rating' => $data['rating'],

            'comment' => $data['comment'],

            'status' => $data['status'],

            'createdAt' => $this->eligibility->formatDate(
                $data['createdAt'] ?? null
            ),

            'updatedAt' => $this->eligibility->formatDate(
                $data['updatedAt'] ?? null
            ),

            'moderation' => null,
        ];
    }

    private function moderationHistory(
        string $eventId,
        string $reviewId
    ): array {
        $resourceId = $eventId . ':' . $reviewId;

        $documents = $this->firestore
            ->collection('audit_logs')
            ->where('resourceId', '=', $resourceId)
            ->documents();

        $history = [];

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            $data = $document->data();

            if (
                !is_array($data) ||
                ($data['resourceId'] ?? null) !== $resourceId ||
                ($data['resourceType'] ?? null) !== 'reviews' ||
                !in_array(
                    $data['action'] ?? null,
                    ['hidden', 'restored'],
                    true
                ) ||
                ($data['actorRole'] ?? null) !== 'admin' ||
                ($data['result'] ?? 'success') !== 'success'
            ) {
                continue;
            }

            $actorId = $data['actorId'] ?? null;

            if (!$this->eligibility->validId($actorId)) {
                continue;
            }

            $actor = $this->getUser($actorId);

            $history[] = [
                'id' => $document->id(),

                'action' => $data['action'],

                'resourceType' => 'reviews',

                'resourceId' => $resourceId,

                'actorId' => $actorId,

                'actorName' => $this->cleanName(
                    $actor['name'] ?? null
                ),

                'actorRole' => 'admin',

                'result' => 'success',

                'changedFields' => ['status'],

                'createdAt' =>
                    $this->eligibility->formatDate(
                        $data['createdAt'] ?? null
                    ),

                // Valor interno para conservar precision temporal.
                '_sortTimestamp' =>
                    $this->preciseTimestamp(
                        $data['createdAt'] ?? null
                    ),
            ];
        }

        usort(
            $history,
            static function (array $a, array $b): int {
                $comparison =
                    $b['_sortTimestamp'] <=>
                    $a['_sortTimestamp'];

                return $comparison !== 0
                    ? $comparison
                    : strcmp($a['id'], $b['id']);
            }
        );

        // No exponer campos internos de ordenamiento.
        foreach ($history as &$entry) {
            unset($entry['_sortTimestamp']);
        }

        unset($entry);

        return $history;
    }

    private function preciseTimestamp(mixed $value): array
    {
        if ($value instanceof \Google\Cloud\Core\Timestamp) {
            $value = $value->get();
        }

        if ($value instanceof \DateTimeInterface) {
            return [
                1,
                (int) $value->format('U'),
                (int) $value->format('u'),
            ];
        }

        return [0, 0, 0];
    }

    private function compareDates(
        mixed $left,
        mixed $right
    ): int {
        try {
            $leftDate = is_string($left) && $left !== ''
                ? new DateTimeImmutable($left)
                : null;

            $rightDate = is_string($right) && $right !== ''
                ? new DateTimeImmutable($right)
                : null;

            return $this->preciseTimestamp($leftDate)
                <=>
                $this->preciseTimestamp($rightDate);

        } catch (Throwable) {
            return strcmp(
                (string) $left,
                (string) $right
            );
        }
    }

    private function getEvent(string $eventId): ?array
    {
        if (!array_key_exists(
            $eventId,
            $this->eventCache
        )) {
            $document = $this->firestore
                ->collection('events')
                ->document($eventId)
                ->snapshot();

            $this->eventCache[$eventId] =
                $document->exists()
                    ? $document->data()
                    : null;
        }

        return $this->eventCache[$eventId];
    }

    private function getUser(string $uid): ?array
    {
        if (!$this->eligibility->validId($uid)) {
            return null;
        }

        if (!array_key_exists(
            $uid,
            $this->userCache
        )) {
            $document = $this->firestore
                ->collection('users')
                ->document($uid)
                ->snapshot();

            $this->userCache[$uid] =
                $document->exists()
                    ? $document->data()
                    : null;
        }

        return $this->userCache[$uid];
    }

    private function cleanName(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' &&
            mb_strlen($value) <= 200
                ? $value
                : null;
    }

    private function matchesSearch(
        array $review,
        string $search
    ): bool {
        foreach ([
            'id',
            'eventId',
            'eventName',
            'sellerId',
            'sellerName',
            'buyerId',
            'buyerName',
            'comment',
        ] as $field) {
            $value = $review[$field] ?? null;

            if (
                is_string($value) &&
                mb_strpos(
                    mb_strtolower($value),
                    $search
                ) !== false
            ) {
                return true;
            }
        }

        return false;
    }
}