<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\UpdatePasswordRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    public function update(UpdateProfileRequest $request): JsonResponse
    {
        try {
            $user = DB::transaction(function () use ($request): User {
                $user = User::query()->whereKey($request->user()->getAuthIdentifier())->lockForUpdate()->firstOrFail();
                $data = $request->safe()->only(['name', 'email', 'phone', 'telegram', 'preferred_contact']);
                $contactErrors = $request->contactErrors($user, $data);

                if ($contactErrors !== []) {
                    throw ValidationException::withMessages($contactErrors);
                }

                $emailChanges = array_key_exists('email', $data) && $data['email'] !== $user->email;

                if ($emailChanges) {
                    // Repeat current-password verification under the User mutex.
                    // A previously validated request cannot race a password change.
                    $password = $request->validated('current_password');

                    if (! is_string($password) || ! Hash::check($password, $user->getAuthPassword())) {
                        throw ValidationException::withMessages(['current_password' => ['Текущий пароль неверен.']]);
                    }

                    Password::broker()->deleteToken($user);
                }

                $user->fill($data);

                if ($emailChanges) {
                    $user->forceFill(['email_verified_at' => null]);
                }

                $user->save();

                if ($emailChanges) {
                    Password::broker()->deleteToken($user);
                }

                return $user->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            return $this->noStore(ApiResponse::error('Этот email уже используется.', 409, [
                'email' => ['Этот email уже используется.'],
            ]));
        }

        return $this->noStore(ApiResponse::success(new UserResource($user)));
    }

    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        DB::transaction(function () use ($request): void {
            $user = User::query()->whereKey($request->user()->getAuthIdentifier())->lockForUpdate()->firstOrFail();

            if (! Hash::check($request->validated('current_password'), $user->getAuthPassword())) {
                throw ValidationException::withMessages(['current_password' => ['Текущий пароль неверен.']]);
            }

            $user->forceFill([
                'password' => Hash::make($request->validated('password')),
                'remember_token' => Str::random(60),
            ])->save();
            $this->revokeAccess($user);
            Password::broker()->deleteToken($user);
            DB::afterCommit(fn () => event(new PasswordReset($user)));
        });

        if ($request->hasSession()) {
            Auth::guard('web')->logoutCurrentDevice();
            Auth::guard('sanctum')->forgetUser();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $this->noStore(ApiResponse::success([
            'message' => 'Пароль изменён. Войдите заново.',
        ]));
    }

    private function revokeAccess(User $user): void
    {
        $user->tokens()->delete();
        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getAuthIdentifier())
            ->delete();
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
