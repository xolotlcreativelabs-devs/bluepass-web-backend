<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterCustomerRequest;
use App\Services\AccountRegistrationService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Kreait\Firebase\Contract\Auth;

class RegisterCustomerController extends Controller
{
    /**
     * Registrar el perfil de un comprador en BluePass.
     */
    public function store(
        RegisterCustomerRequest $request,
        Auth $auth,
        FirestoreClient $firestore
    ): JsonResponse {
        return app(AccountRegistrationService::class)
            ->registerCustomer(
                $request->validated(),
                $auth,
                $firestore
            );
    }
}