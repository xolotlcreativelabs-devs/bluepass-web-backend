<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterSellerRequest;
use App\Services\AccountRegistrationService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Kreait\Firebase\Contract\Auth;

class RegisterSellerController extends Controller
{
    public function store(
        RegisterSellerRequest $request,
        Auth $auth,
        FirestoreClient $firestore,
        AccountRegistrationService $registration
    ): JsonResponse {
        return $registration->registerSeller(
            $request->validated(),
            $auth,
            $firestore
        );
    }
}