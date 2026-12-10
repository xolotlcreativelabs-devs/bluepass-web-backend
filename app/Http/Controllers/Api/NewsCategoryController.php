<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NewsCategoryService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class NewsCategoryController extends Controller
{
    public function index(
        Request $request,
        FirestoreClient $firestore,
        NewsCategoryService $categoryService
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!is_string($uid) || $uid === '') {
            return response()->json([
                'message' => 'No fue posible verificar la identidad.',
            ], 401);
        }

        if ($role !== 'admin') {
            return response()->json([
                'message' => 'No tienes permisos para consultar categorias.',
            ], 403);
        }

        try {
            $categories = $categoryService->categories($firestore);

            return response()->json([
                'message' => 'Categorias consultadas correctamente.',
                'categories' => $categories,
                'total' => count($categories),
            ], 200)->header('Cache-Control', 'no-store');

        } catch (Throwable $exception) {
            Log::error('Error al consultar categorias de noticias', [
                'exception' => get_class($exception),
            ]);

            return response()->json([
                'message' => 'No fue posible consultar las categorias.',
            ], 500);
        }
    }
}
