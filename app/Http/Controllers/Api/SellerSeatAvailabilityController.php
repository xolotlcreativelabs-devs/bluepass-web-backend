<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SeatMapAvailabilityService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SellerSeatAvailabilityController extends Controller
{
    public function show(
        Request $request,
        string $eventId,
        string $elementId,
        FirestoreClient $firestore,
        SeatMapAvailabilityService $service
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (
            !is_string($uid) ||
            !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $uid)
        ) {
            return $this->respond([
                'message' => 'Authentication required.',
            ], 401);
        }

        if ($role !== 'seller') {
            return $this->respond([
                'message' => 'Access denied.',
            ], 403);
        }

        if (
            !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $eventId) ||
            !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $elementId)
        ) {
            return $this->respond([
                'message' => 'Invalid event or section.',
            ], 404);
        }

        if (
            $request->query() !== [] ||
            $request->allFiles() !== [] ||
            trim($request->getContent()) !== ''
        ) {
            return $this->respond([
                'message' => 'Invalid parameters.',
            ], 422);
        }

        try {
            $result = $service->seller(
                $firestore,
                $uid,
                $eventId,
                $elementId
            );

            $code = $result['code'];

            unset($result['code']);

            return $this->respond($result, $code);

        } catch (Throwable $exception) {
            Log::error('Seat availability query failed.', [
                'eventId' => $eventId,
                'exception' => get_class($exception),
            ]);

            return $this->respond([
                'message' => 'Unable to query seat availability.',
            ], 500);
        }
    }

    private function respond(
        array $data,
        int $code
    ): JsonResponse {
        return response()
            ->json($data, $code)
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}