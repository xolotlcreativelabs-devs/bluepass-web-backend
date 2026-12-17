<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SeatMapSeatGenerationService;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class SellerSeatGenerationController extends Controller
{
    public function generate(
        Request $request,
        string $eventId,
        FirestoreClient $firestore,
        SeatMapSeatGenerationService $service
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

        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $eventId)) {
            return $this->respond([
                'message' => 'Event not found.',
            ], 404);
        }

        if (
            $request->query->count() > 0 ||
            count($request->allFiles()) > 0
        ) {
            return $this->respond([
                'message' => 'Invalid parameters.',
            ], 422);
        }

        if (!$request->isJson()) {
            return $this->respond([
                'message' => 'JSON required.',
            ], 415);
        }

        if (strlen($request->getContent()) > 10000) {
            return $this->respond([
                'message' => 'Request too large.',
            ], 413);
        }

        $input = json_decode(
            $request->getContent(),
            true
        );

        if (
            json_last_error() !== JSON_ERROR_NONE ||
            !is_array($input) ||
            array_is_list($input)
        ) {
            return $this->respond([
                'message' => 'Invalid JSON.',
            ], 422);
        }

        try {
            $result = $service->generate(
                $firestore,
                $uid,
                $eventId,
                $input
            );

            $code = $result['code'];

            unset($result['code']);

            return $this->respond($result, $code);

        } catch (ValidationException $exception) {
            return $this->respond([
                'message' => 'Invalid seat configuration.',
                'errors' => $exception->errors(),
            ], 422);

        } catch (AbortedException) {
            return $this->respond([
                'message' => 'Inventory busy. Retry the operation.',
            ], 503)->header('Retry-After', '1');

        } catch (Throwable $exception) {
            Log::error('Seat generation failed.', [
                'eventId' => $eventId,
                'exception' => get_class($exception),
            ]);

            return $this->respond([
                'message' => 'Unable to generate seats.',
            ], 500);
        }
    }

    private function respond(
        array $data,
        int $status
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}