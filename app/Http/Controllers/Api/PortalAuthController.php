<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\PortalForgotPasswordRequest;
use App\Http\Requests\PortalLoginRequest;
use App\Http\Requests\PortalResetPasswordRequest;
use App\Services\PortalAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PortalAuthController extends Controller
{
    public function __construct(
        private PortalAuthService $auth,
    ) {}

    public function login(PortalLoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->auth->attemptLogin($validated['email'], $validated['password']);

        if (! $result['ok']) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        return response()->json($result['payload']);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(null, 204);
    }

    public function forgotPassword(PortalForgotPasswordRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->auth->issuePasswordReset($validated['email']);

        return response()->json(['message' => 'If the email exists, a reset link has been sent.']);
    }

    public function resetPassword(PortalResetPasswordRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->auth->resetPassword(
            $validated['email'],
            $validated['token'],
            $validated['password'],
        );

        if (! $result['ok']) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        return response()->json(['message' => 'Password reset successful']);
    }
}
