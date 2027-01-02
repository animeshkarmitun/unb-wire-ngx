<?php

namespace App\Services;

use App\Mail\SendPortalResetPassword;
use App\Models\ClientUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class PortalAuthService
{
    /**
     * @return array{ok: true, payload: array<string, mixed>}|array{ok: false, status: int, message: string}
     */
    public function attemptLogin(string $email, string $password): array
    {
        $user = ClientUser::where('email', $email)->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            return ['ok' => false, 'status' => 422, 'message' => 'Invalid credentials'];
        }

        if ($user->status !== 'active') {
            return ['ok' => false, 'status' => 403, 'message' => 'Account is not active'];
        }

        $client = $user->client;
        if (! $client || $client->status !== 'active') {
            return ['ok' => false, 'status' => 403, 'message' => 'Client is suspended'];
        }

        $token = $user->createToken('portal')->plainTextToken;
        $user->update(['last_login_at' => now()]);

        $initials = collect(explode(' ', $client->name))
            ->map(fn ($w) => strtoupper(substr($w, 0, 1)))
            ->take(2)
            ->implode('');

        return [
            'ok' => true,
            'payload' => [
                'token' => $token,
                'client_user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'client_role_id' => $user->client_role_id,
                    'client' => [
                        'name' => $client->name,
                        'initials' => $initials,
                    ],
                ],
            ],
        ];
    }

    public function issuePasswordReset(string $email): void
    {
        $user = ClientUser::where('email', $email)->first();
        if (! $user) {
            return;
        }

        DB::table('password_reset_tokens')->where('email', $user->email)->delete();

        $token = Str::random(64);

        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);

        Mail::to($user->email)->queue(new SendPortalResetPassword($user->email, $token));
    }

    /**
     * @return array{ok: true}|array{ok: false, status: int, message: string}
     */
    public function resetPassword(string $email, string $token, string $password): array
    {
        $record = DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();

        if (! $record || ! Hash::check($token, $record->token)) {
            return ['ok' => false, 'status' => 422, 'message' => 'Invalid or expired reset token'];
        }

        $createdAt = Carbon::parse($record->created_at);
        if ($createdAt->diffInMinutes(now()) > 60) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();

            return ['ok' => false, 'status' => 422, 'message' => 'Reset token has expired'];
        }

        $resetUser = ClientUser::where('email', $email)->first();
        if ($resetUser) {
            $resetUser->update(['password' => Hash::make($password)]);
            $resetUser->tokens()->delete();
        }

        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return ['ok' => true];
    }
}
