<?php

namespace App\Http\Middleware;

use App\Models\ClientUser;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsurePortalSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (! $token) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $accessToken = PersonalAccessToken::findToken($token);

        if (! $accessToken) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $user = $accessToken->tokenable;

        if (! $user || ! $user instanceof ClientUser) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        if ($user->status !== 'active') {
            return response()->json(['message' => 'Account deactivated'], 403);
        }

        $client = $user->client;
        if (! $client || $client->status !== 'active') {
            return response()->json(['message' => 'Client suspended'], 403);
        }

        $user->withAccessToken($accessToken);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('clientUser', $user);
        $request->attributes->set('client', $client);

        return $next($request);
    }
}
