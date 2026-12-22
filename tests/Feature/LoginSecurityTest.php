<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Validated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LoginSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    #[Test]
    public function cookie_login_upgrades_bcrypt_under_user_mutex_without_unlocked_attempt(): void
    {
        $user = User::factory()->create(['password' => Hash::make('Login-test-pass42')]);
        Hash::driver('bcrypt')->setRounds(5);
        $legacyValidatedEvents = 0;
        Event::listen(Validated::class, function () use (&$legacyValidatedEvents) { $legacyValidatedEvents++; });
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'Login-test-pass42'])->assertOk();
        $this->assertSame(0, $legacyValidatedEvents, 'Do not enter SessionGuard unlocked validation -> automatic rehash.');
        $this->assertSame(5, password_get_info($user->fresh()->password)['options']['cost']);
        $this->assertTrue(Hash::check('Login-test-pass42', $user->fresh()->password));
    }

    #[Test]
    public function password_change_after_login_snapshot_is_never_overwritten_by_old_password(): void
    {
        $user = User::factory()->create(['password' => Hash::make('Login-old-pass42')]);
        Hash::driver('bcrypt')->setRounds(5);
        Event::listen(Login::class, function ($event) use ($user) {
            if ($event->user->id !== $user->id) {
                return;
            }
            // Deterministic scheduling boundary: the credential transaction finished,
            // then a reset wins before the login cookie is returned to the browser.
            DB::transaction(function () use ($user) {
                $fresh = User::query()->lockForUpdate()->findOrFail($user->id);
                $fresh->forceFill(['password' => Hash::make('Login-new-pass42'), 'remember_token' => Str::random(60)])->save();
                $fresh->tokens()->delete();
                DB::table('sessions')->where('user_id', $fresh->id)->delete();
            });
        });
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'Login-old-pass42'])->assertOk();
        $this->assertTrue(Hash::check('Login-new-pass42', $user->fresh()->password));
        $this->assertFalse(Hash::check('Login-old-pass42', $user->fresh()->password));
        $this->postJson('/api/auth/token', ['email' => $user->email, 'password' => 'Login-old-pass42'])->assertUnauthorized();
        $this->postJson('/api/auth/token', ['email' => $user->email, 'password' => 'Login-new-pass42'])->assertOk();
    }
}
