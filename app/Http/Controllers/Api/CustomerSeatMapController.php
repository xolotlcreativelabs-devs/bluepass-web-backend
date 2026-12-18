<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PublicSeatMapService;
use App\Services\SeatMapReservationService;
use App\Services\SeatMapOrderService;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CustomerSeatMapController extends Controller
{
    public function map(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        PublicSeatMapService $service
    ): JsonResponse {
        return $this->read(
            $request,
            $eventId,
            $firestore,
            $service,
            'map'
        );
    }

    public function inventory(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        PublicSeatMapService $service
    ): JsonResponse {
        return $this->read(
            $request,
            $eventId,
            $firestore,
            $service,
            'inventory'
        );
    }

    public function seats(
        Request $request,
        string $eventId,
        string $elementId,
        FirestoreClient $firestore,
        PublicSeatMapService $service
    ): JsonResponse {
        return $this->read(
            $request,
            $eventId,
            $firestore,
            $service,
            'seats',
            $elementId
        );
    }

    public function reserve(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        SeatMapReservationService $service
    ): JsonResponse {
        return $this->write(
            $request,
            $eventId,
            $firestore,
            fn (string $uid, string $key, array $input): array =>
                $service->create(
                    $firestore,
                    $uid,
                    $eventId,
                    $key,
                    $input
                )
        );
    }

    public function order(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        SeatMapOrderService $service
    ): JsonResponse {
        $email = $request->attributes->get(
            'firebase_verified_email'
        );

        return $this->write(
            $request,
            $eventId,
            $firestore,
            fn (string $uid, string $key, array $input): array =>
                $service->create(
                    $firestore,
                    $uid,
                    $eventId,
                    $key,
                    $input,
                    is_string($email) ? $email : null
                )
        );
    }

    private function read(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        PublicSeatMapService $service,
        string $resource,
        ?string $elementId = null
    ): JsonResponse {
        if (
            !$this->validId($eventId) ||
            ($elementId !== null && !$this->validId($elementId))
        ) {
            return $this->respond([
                'code' => 404,
                'message' => 'Event or section not found.',
            ]);
        }

        if (
            $request->query() !== [] ||
            $request->allFiles() !== [] ||
            !$this->hasEmptyReadBody($request)
        ) {
            return $this->respond([
                'code' => 422,
                'message' => 'Invalid request parameters.',
            ]);
        }

        if (!$this->enabled($firestore)) {
            return $this->unavailable();
        }

        try {
            return $this->respond(
                $service->read(
                    $firestore,
                    $eventId,
                    $resource,
                    $elementId
                )
            );
        } catch (Throwable $exception) {
            return $this->failure($exception);
        }
    }

    private function write(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        callable $operation
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');

        $role = $request->attributes->get('firebase_role');

        if (!$this->validId($uid)) {
            return $this->respond([
                'code' => 401,
                'message' => 'Authentication required.',
            ]);
        }

        if ($role !== 'customer') {
            return $this->respond([
                'code' => 403,
                'message' => 'Customer access required.',
            ]);
        }

        if (!$this->validId($eventId)) {
            return $this->respond([
                'code' => 404,
                'message' => 'Event not found.',
            ]);
        }

        if (!$this->enabled($firestore)) {
            return $this->unavailable();
        }

        if (
            !$request->isJson() ||
            $request->query() !== [] ||
            $request->allFiles() !== [] ||
            strlen($request->getContent()) > 32768
        ) {
            return $this->respond([
                'code' => 422,
                'message' => 'Invalid JSON request.',
            ]);
        }

        $key = $request->header('Idempotency-Key');

        if (
            !is_string($key) ||
            !preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $key)
        ) {
            return $this->respond([
                'code' => 422,
                'message' => 'Invalid Idempotency-Key.',
            ]);
        }

        try {
            $input = json_decode(
                $request->getContent(),
                true,
                32,
                JSON_THROW_ON_ERROR
            );

            if (
                !is_array($input) ||
                array_is_list($input)
            ) {
                return $this->respond([
                    'code' => 422,
                    'message' => 'Invalid request body.',
                ]);
            }

            return $this->respond(
                $operation($uid, $key, $input)
            );

        } catch (\JsonException) {
            return $this->respond([
                'code' => 422,
                'message' => 'Invalid JSON request.',
            ]);

        } catch (Throwable $exception) {
            return $this->failure($exception);
        }
    }

    private function hasEmptyReadBody(
        Request $request
    ): bool {
        $body = trim($request->getContent());

        if ($body === '') {
            return true;
        }

        if (!$request->isJson()) {
            return false;
        }

        if (strlen($body) > 32) {
            return false;
        }

        try {
            $decoded = json_decode(
                $body,
                true,
                4,
                JSON_THROW_ON_ERROR
            );

            return $decoded === [];

        } catch (\JsonException) {
            return false;
        }
    }

    // BLUEPASS_CUSTOMER_ENVIRONMENT_GUARD

    private function enabled(
        FirestoreClient $firestore
    ): bool {
        return \App\Services\CommercialSeatMapEnvironment::customerApiEnabled(
            $firestore
        );
    }

    private function unavailable(): JsonResponse
    {
        return $this->respond([
            'code' => 404,
            'message' => 'Commercial checkout unavailable.',
        ]);
    }

    private function failure(
        Throwable $exception
    ): JsonResponse {
        Log::error('Commercial customer API error', [
            'exception' => get_class($exception),
        ]);

        if ($exception instanceof AbortedException) {
            return $this->respond([
                'code' => 503,
                'message' => 'Inventory busy. Retry the request.',
            ])->header('Retry-After', '1');
        }

        return $this->respond([
            'code' => 500,
            'message' => 'Commercial operation could not be completed.',
        ]);
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $value
            ) === 1;
    }

    private function respond(array $result): JsonResponse
    {
        $status = $result['code'] ?? 500;

        unset($result['code']);

        return response()->json(
            $result,
            $status
        )->header(
            'Cache-Control',
            'private, no-store, no-cache, must-revalidate'
        );
    }
}