<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdatePortalPasswordRequest;
use App\Http\Requests\UpdatePortalProfileRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class PortalProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->attributes->get('clientUser');
        $client = $request->attributes->get('client');

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'can_manage_delivery' => (bool) $user->can_manage_delivery,
            'client_role' => [
                'name' => $user->clientRole?->name,
            ],
            'client' => [
                'name' => $client->name,
                'initials' => $this->clientInitials($client->name),
                'status' => $client->status,
            ],
            'last_login_at' => $user->last_login_at?->toISOString(),
        ]);
    }

    public function update(UpdatePortalProfileRequest $request): JsonResponse
    {
        $user = $request->attributes->get('clientUser');
        $client = $request->attributes->get('client');

        $user->update($request->validated());

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'client_role' => [
                'name' => $user->clientRole?->name,
            ],
            'client' => [
                'name' => $client->name,
                'initials' => $this->clientInitials($client->name),
                'status' => $client->status,
            ],
            'last_login_at' => $user->last_login_at?->toISOString(),
        ]);
    }

    public function updatePassword(UpdatePortalPasswordRequest $request): JsonResponse
    {
        $user = $request->attributes->get('clientUser');
        $validated = $request->validated();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'message' => 'The current password is incorrect.',
                'errors' => ['current_password' => ['The current password is incorrect.']],
            ], 422);
        }

        $user->update(['password' => Hash::make($validated['password'])]);
        $currentTokenId = $user->currentAccessToken()?->id;
        $user->tokens()->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))->delete();

        return response()->json(['message' => 'Password updated']);
    }

    private function clientInitials(string $name): string
    {
        return collect(explode(' ', $name))
            ->map(fn ($w) => strtoupper(substr($w, 0, 1)))
            ->take(2)
            ->implode('');
    }
}
