<?php

namespace App\Providers;

use App\Models\ItemResponse;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        View::composer('layouts.app', function ($view): void {
            $user = auth()->user();
            $view->with('unread', $user ? ItemResponse::unreadFor($user) : 0);
        });

        ResetPassword::createUrlUsing(function ($user, string $token): string {
            return rtrim(config('minskfound.frontend_url'), '/').'/reset-password?'.http_build_query(['token' => $token, 'email' => $user->email]);
        });
        $authKey = function (Request $request): string {
            $email = $request->input('email', '');

            return hash('sha256', (is_string($email) ? mb_strtolower(trim($email)) : '').'|'.$request->ip());
        };
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(config('minskfound.rates.auth'))->by($authKey($request)));
        RateLimiter::for('registration', fn (Request $request) => Limit::perMinute(config('minskfound.rates.registration'))->by($request->ip()));
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(config('minskfound.rates.password_reset'))->by($request->ip()));
        RateLimiter::for('responses', fn (Request $request) => Limit::perMinute(config('minskfound.rates.responses'))->by((string) $request->user()?->id));
        RateLimiter::for('reports', fn (Request $request) => Limit::perMinute(config('minskfound.rates.reports'))->by((string) $request->user()?->id));
        RateLimiter::for('contact', fn (Request $request) => Limit::perMinute(config('minskfound.rates.contact'))->by((string) $request->user()?->id));
    }
}
