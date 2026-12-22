<?php

namespace App\Http\Controllers\Api;

use App\Enums\ContactMethod;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\TokenRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        try {
            $user = DB::transaction(function () use ($request): User {
                $data = $request->safe()->only(['name', 'email', 'password', 'phone', 'telegram', 'preferred_contact']);
                $data['password'] = Hash::make($data['password']);
                $data['preferred_contact'] ??= ContactMethod::Email;
                $user = new User;
                $user->fill($data);
                // Neither client input nor mass assignment can select an elevated role.
                $user->forceFill(['role' => Role::User]);
                $user->save();

                return $user->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            return $this->noStore(ApiResponse::error('Этот email уже используется.', 422, [
                'email' => ['Этот email уже используется.'],
            ]));
        }

        Auth::guard('web')->login($user, false);
        $request->session()->regenerate(true);

        return $this->noStore(ApiResponse::success(new UserResource($user), 201));
    }

    public function login(LoginRequest $request): JsonResponse
    {
        // Do not use unlocked guard->attempt(): its automatic rehash can restore
        // an old password while another request commits a reset or password change.
        $user = app(Timebox::class)->call(function (Timebox $timebox) use ($request): ?User {
            $user = DB::transaction(function () use ($request): ?User {
                $user = User::query()->where('email', $request->validated('email'))->lockForUpdate()->first();
                if (! $user || ! Hash::check($request->validated('password'), $user->getAuthPassword())) {
                    return null;
                }
                if (Hash::needsRehash($user->getAuthPassword())) {
                    $user->forceFill(['password' => Hash::make($request->validated('password'))])->save();
                }
                return $user;
            });
            if ($user) {
                $timebox->returnEarly();
            }
            return $user;
        }, 200000);
        if (! $user) {
            return $this->noStore(ApiResponse::error('Неверный email или пароль.', 401));
        }
        // login() does not rehash. If a reset commits after the lock is released,
        // Sanctum AuthenticateSession rejects this old password-hash snapshot.
        Auth::guard('web')->login($user, false);
        $request->session()->regenerate(true);

        return $this->noStore(ApiResponse::success(new UserResource($user)));
    }

    public function token(TokenRequest $request): JsonResponse
    {
        // Do not call login/attempt here: this endpoint never establishes a web session.
        $data = app(Timebox::class)->call(function (Timebox $timebox) use ($request): ?array {
            $result = DB::transaction(function () use ($request): ?array {
                $user = User::query()->where('email', $request->validated('email'))->lockForUpdate()->first();

                if ($user === null || ! Hash::check($request->validated('password'), $user->getAuthPassword())) {
                    return null;
                }

                if (Hash::needsRehash($user->getAuthPassword())) {
                    $user->forceFill(['password' => Hash::make($request->validated('password'))])->save();
                }

                // The same User lock serializes token issuance with password resets.
                $expiresAt = now()->startOfSecond()->addMinutes(120);
                $token = $user->createToken($request->validated('device_name', 'api'), ['*'], $expiresAt);

                return [
                    'user' => new UserResource($user),
                    'token' => $token->plainTextToken,
                    'token_type' => 'Bearer',
                    'expires_at' => $expiresAt->toISOString(),
                ];
            });

            if ($result !== null) {
                $timebox->returnEarly();
            }

            return $result;
        }, 200000);

        if ($data === null) {
            return $this->noStore(ApiResponse::error('Неверный email или пароль.', 401));
        }

        return $this->noStore(ApiResponse::success($data));
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            // Bearer logout revokes only the actual token used for authentication.
            $token->delete();
        } else {
            $this->invalidateCurrentSession($request);
        }

        return $this->noStore(ApiResponse::success(null, 204));
    }

    public function logoutAll(Request $request): JsonResponse
    {
        DB::transaction(function () use ($request): void {
            $user = User::query()->whereKey($request->user()->getAuthIdentifier())->lockForUpdate()->firstOrFail();
            $user->forceFill(['remember_token' => Str::random(60)])->save();
            $this->revokeAccess($user);
        });
        $this->invalidateCurrentSession($request);

        return $this->noStore(ApiResponse::success(null, 204));
    }

    public function me(Request $request): JsonResponse
    {
        return $this->noStore(ApiResponse::success(new UserResource($request->user())));
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        app(Timebox::class)->call(function () use ($request): void {
            try {
                // The native broker hashes its token and sends it only through the notification/mail channel.
                // INVALID_USER and RESET_THROTTLED intentionally have the same public response as success.
                Password::broker()->sendResetLink($request->safe()->only(['email']));
            } catch (Throwable $exception) {
                // A mail outage must not make the response reveal whether an account exists.
                // Never log the exception message/object, email, token, URL, or request body.
                Log::warning('Не удалось отправить уведомление о сбросе пароля.', [
                    'exception_type' => $exception::class,
                ]);
            }
            // Keep the broker's minimum failure duration even if mail delivery throws.
        }, 200000);

        return $this->noStore(ApiResponse::success([
            'message' => 'Если аккаунт с указанным email существует, на него будет отправлена инструкция по сбросу пароля.',
        ]));
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $resetUser = null;
        $status = DB::transaction(function () use ($request, &$resetUser): string {
            // Lock before broker validation, not just in its callback: concurrent requests
            // cannot both consume the same reset link or mint a token during revocation.
            User::query()->where('email', $request->validated('email'))->lockForUpdate()->first();

            return Password::broker()->reset(
                $request->safe()->only(['email', 'token', 'password', 'password_confirmation']),
                function (User $user, string $password) use (&$resetUser): void {
                    $user->forceFill([
                        'password' => Hash::make($password),
                        'remember_token' => Str::random(60),
                    ])->save();
                    $this->revokeAccess($user);
                    $resetUser = $user;
                    DB::afterCommit(fn () => event(new PasswordReset($user)));
                },
            );
        });

        if ($status !== Password::PASSWORD_RESET) {
            return $this->noStore(ApiResponse::error('Ссылка для сброса пароля недействительна или устарела.', 422, [
                'token' => ['Ссылка для сброса пароля недействительна или устарела.'],
            ]));
        }

        $this->invalidateCurrentSession($request, $resetUser);

        return $this->noStore(ApiResponse::success([
            'message' => 'Пароль изменён. Войдите заново.',
        ]));
    }

    private function revokeAccess(User $user): void
    {
        $user->tokens()->delete();
        // Production uses database sessions. Respect the configured connection/table;
        // array-backed test sessions are additionally invalidated on the current request.
        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getAuthIdentifier())
            ->delete();
    }

    private function invalidateCurrentSession(Request $request, ?User $onlyUser = null): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $guard = Auth::guard('web');

        if ($onlyUser !== null && $guard->check() && $guard->id() !== $onlyUser->getAuthIdentifier()) {
            return;
        }

        // Ordinary logout must not rotate remember_token and log out other devices.
        $guard->logoutCurrentDevice();
        // StartSession may ask the default Sanctum guard for user_id when saving.
        // Clear its cached principal without recreating the logged-out web guard.
        Auth::guard('sanctum')->forgetUser();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
