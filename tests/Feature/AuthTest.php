<?php

namespace Tests\Feature;

use App\Enums\ContactMethod;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        // Never let these tests refresh a developer/production database.
        self::assertSame('sqlite', config('database.default'));
        self::assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'session.driver' => 'database',
            'session.connection' => 'sqlite',
            'session.table' => 'sessions',
            'session.lottery' => [0, 100],
            'session.secure' => false,
            'session.domain' => null,
            'sanctum.stateful' => ['localhost'],
            'minskfound.frontend_url' => 'https://frontend.example.test',
        ]);
        $this->freshRequestState();
    }

    public function test_registration_creates_only_a_user_and_regenerates_the_cookie_session_and_csrf_token(): void
    {
        $csrf = $this->getJson('/sanctum/csrf-cookie')->assertNoContent();
        $oldId = $this->sessionId($csrf);
        $oldCsrf = $csrf->getCookie('XSRF-TOKEN')->getValue();
        $this->asBrowser($oldId);

        $response = $this->postJson('/api/auth/register', [
            ...$this->registration(),
            'email' => '  New.User@Example.Test  ',
            'phone' => '+375 (29) 123-45-67',
            'telegram' => 'new_user',
            'preferred_contact' => 'telegram',
        ])->assertCreated()
            ->assertJsonPath('data.email', 'new.user@example.test')
            ->assertJsonPath('data.role', 'user')
            ->assertJsonPath('data.telegram', 'new_user')
            ->assertJsonPath('data.preferred_contact', 'telegram');

        $user = User::query()->sole();
        self::assertSame(Role::User, $user->role);
        self::assertSame(ContactMethod::Telegram, $user->preferred_contact);
        self::assertTrue(Hash::check('aaaaaaaa', $user->password));
        self::assertNotSame('aaaaaaaa', $user->password);
        self::assertNotSame($oldId, $this->sessionId($response));
        self::assertNotSame($oldCsrf, $response->getCookie('XSRF-TOKEN')->getValue());
        $response->assertSessionHas(Auth::guard('web')->getName(), $user->id);
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertPrivateResponse($response);
        $this->assertNoSecrets($response->json('data'));
    }

    #[DataProvider('registrationServerFields')]
    public function test_registration_cannot_set_role_or_server_owned_fields(string $field, mixed $value): void
    {
        $this->postJson('/api/auth/register', [...$this->registration(), $field => $value])
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertGuest('web');
    }

    public static function registrationServerFields(): array
    {
        return [
            'admin role' => ['role', 'admin'],
            'moderator role' => ['role', 'moderator'],
            'identity' => ['id', 900],
            'ownership' => ['user_id', 900],
            'verification' => ['email_verified_at', '2026-01-01T00:00:00Z'],
            'remember token' => ['remember_token', 'chosen-by-client'],
        ];
    }

    public function test_registration_normalizes_email_before_case_insensitive_uniqueness_validation(): void
    {
        User::factory()->create(['email' => 'existing@example.test']);

        $this->postJson('/api/auth/register', [...$this->registration(), 'email' => ' EXISTING@EXAMPLE.TEST '])
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('users', 1);
    }

    #[DataProvider('invalidRegistrationPasswords')]
    public function test_registration_validates_password_and_confirmation(array $input, string $field): void
    {
        $this->postJson('/api/auth/register', array_replace($this->registration(), $input))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('users', 0);
    }

    public static function invalidRegistrationPasswords(): array
    {
        return [
            'short' => [['password' => '1234567', 'password_confirmation' => '1234567'], 'password'],
            'mismatch' => [['password_confirmation' => 'not-the-password'], 'password'],
            'missing confirmation' => [['password_confirmation' => null], 'password_confirmation'],
            'array instead of password' => [['password' => ['aaaaaaaa']], 'password'],
            'bcrypt NUL byte' => [['password' => "aaaa\0aaa", 'password_confirmation' => "aaaa\0aaa"], 'password'],
            'bcrypt ASCII overflow' => [['password' => str_repeat('a', 73), 'password_confirmation' => str_repeat('a', 73)], 'password'],
            'bcrypt UTF-8 overflow' => [['password' => str_repeat('я', 37), 'password_confirmation' => str_repeat('я', 37)], 'password'],
        ];
    }

    #[DataProvider('selectedContactFields')]
    public function test_registration_requires_the_selected_contact(string $method, string $field): void
    {
        $this->postJson('/api/auth/register', [...$this->registration(), 'preferred_contact' => $method])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('users', 0);
    }

    public static function selectedContactFields(): array
    {
        return ['phone' => ['phone', 'phone'], 'telegram' => ['telegram', 'telegram']];
    }

    public function test_cookie_login_regenerates_the_session_and_does_not_issue_a_bearer_token(): void
    {
        $user = User::factory()->create();
        $csrf = $this->getJson('/sanctum/csrf-cookie')->assertNoContent();
        $oldId = $this->sessionId($csrf);
        $this->asBrowser($oldId);

        $response = $this->postJson('/api/auth/login', ['email' => ' '.strtoupper($user->email).' ', 'password' => 'password'])
            ->assertOk()->assertJsonPath('data.id', $user->id);

        self::assertNotSame($oldId, $this->sessionId($response));
        $response->assertSessionHas(Auth::guard('web')->getName(), $user->id);
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertNoSecrets($response->json('data'));
        $this->assertPrivateResponse($response);
    }

    public function test_login_does_not_allow_a_persistent_remember_cookie(): void
    {
        $user = User::factory()->create();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password', 'remember' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('remember');
        $this->assertGuest('web');
    }

    public function test_failed_login_has_the_same_safe_response_for_unknown_email_and_wrong_password(): void
    {
        $user = User::factory()->create();
        $wrong = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertUnauthorized();
        $this->asStateless();
        $unknown = $this->postJson('/api/auth/login', ['email' => 'missing@example.test', 'password' => 'wrong-password'])
            ->assertUnauthorized();

        self::assertSame($wrong->json(), $unknown->json());
        self::assertStringNotContainsString($user->email, $wrong->getContent());
        self::assertStringNotContainsString('wrong-password', $wrong->getContent());
        $this->assertGuest('web');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_token_endpoint_is_stateless_and_issues_a_hashed_two_hour_sanctum_token(): void
    {
        $this->freezeSecond();
        $this->enforceCsrf();
        $user = User::factory()->withPhone()->create();

        // Even a first-party Origin must not add session/CSRF middleware here.
        $response = $this->postJson('/api/auth/token', [
            'email' => strtoupper($user->email), 'password' => 'password', 'device_name' => 'Postman',
        ], ['Origin' => 'http://localhost'])->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.email', $user->email)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.expires_at', now()->addMinutes(120)->toISOString())
            ->assertCookieMissing(config('session.cookie'));

        $stored = PersonalAccessToken::query()->sole();
        [$id, $secret] = explode('|', $response->json('data.token'), 2);
        self::assertSame((string) $stored->id, $id);
        self::assertSame(hash('sha256', $secret), $stored->token);
        self::assertSame('Postman', $stored->name);
        self::assertSame(now()->addMinutes(120)->toISOString(), $stored->expires_at->toISOString());
        self::assertNotSame($secret, $stored->token);
        $this->assertGuest('web');
        $this->assertDatabaseCount('sessions', 0);
        $this->assertPrivateResponse($response);
        $this->assertNoSecrets($response->json('data.user'));

        $this->asStateless();
        $this->getJson('/api/auth/me', $this->bearer($response->json('data.token')))
            ->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_token_endpoint_uses_credentials_not_an_existing_browser_identity(): void
    {
        $browserUser = User::factory()->create();
        $tokenUser = User::factory()->create();
        $login = $this->login($browserUser);
        $this->asBrowser($this->sessionId($login));
        $this->enforceCsrf();

        $response = $this->postJson('/api/auth/token', ['email' => $tokenUser->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('data.user.id', $tokenUser->id)
            ->assertCookieMissing(config('session.cookie'));

        self::assertSame($tokenUser->id, PersonalAccessToken::findToken($response->json('data.token'))->tokenable_id);
        $this->assertDatabaseHas('sessions', ['user_id' => $browserUser->id]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $tokenUser->id]);
    }

    #[DataProvider('tokenServerFields')]
    public function test_token_ttl_abilities_and_identity_cannot_be_selected_by_the_client(string $field, mixed $value): void
    {
        $user = User::factory()->create();
        $this->postJson('/api/auth/token', ['email' => $user->email, 'password' => 'password', $field => $value])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public static function tokenServerFields(): array
    {
        return [
            'ttl' => ['expires_in', 86400],
            'expiration' => ['expires_at', '2099-01-01T00:00:00Z'],
            'abilities' => ['abilities', ['*']],
            'role' => ['role', 'admin'],
        ];
    }

    public function test_token_rejects_invalid_credentials_without_a_session_or_token(): void
    {
        $user = User::factory()->create();
        $wrong = $this->postJson('/api/auth/token', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertUnauthorized()->assertCookieMissing(config('session.cookie'));
        $unknown = $this->postJson('/api/auth/token', ['email' => 'unknown@example.test', 'password' => 'wrong-password'])
            ->assertUnauthorized()->assertCookieMissing(config('session.cookie'));

        self::assertSame($wrong->json(), $unknown->json());
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('sessions', 0);
        $this->assertGuest('web');
    }

    public function test_issued_token_is_rejected_after_two_hours(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $token = $this->postJson('/api/auth/token', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->json('data.token');
        $this->asStateless();
        $this->getJson('/api/auth/me', $this->bearer($token))->assertOk();
        $this->travel(121)->minutes();
        $this->asStateless();
        $this->getJson('/api/auth/me', $this->bearer($token))->assertUnauthorized();
    }

    public function test_me_requires_authentication_and_exposes_only_the_current_profile_without_secrets(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized();
        $user = User::factory()->withPhone()->create(['telegram' => 'private_user']);
        $other = User::factory()->create();
        $token = $user->createToken('test', ['*'], now()->addHours(2))->plainTextToken;
        $this->asStateless();

        $response = $this->getJson('/api/auth/me', $this->bearer($token))
            ->assertOk()->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.email', $user->email)->assertJsonPath('data.phone', $user->phone);
        self::assertStringNotContainsString($other->email, $response->getContent());
        $this->assertNoSecrets($response->json('data'));
        $this->assertPrivateResponse($response);

        foreach (['email', 'phone', 'telegram', 'preferred_contact', 'password', 'remember_token'] as $field) {
            self::assertArrayNotHasKey($field, $user->toArray());
        }
    }

    public function test_bearer_logout_revokes_only_the_current_token(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $current = $user->createToken('current', ['*'], now()->addHours(2));
        $second = $user->createToken('second', ['*'], now()->addHours(2));
        $foreign = $other->createToken('foreign', ['*'], now()->addHours(2));
        $session = $this->storeSession($user);

        $this->postJson('/api/auth/logout', [], $this->bearer($current->plainTextToken))->assertNoContent();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $current->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $second->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $foreign->accessToken->id]);
        $this->assertDatabaseHas('sessions', ['id' => $session]);
        $this->asStateless();
        $this->getJson('/api/auth/me', $this->bearer($current->plainTextToken))->assertUnauthorized();
        $this->asStateless();
        $this->getJson('/api/auth/me', $this->bearer($second->plainTextToken))->assertOk();
    }

    public function test_cookie_logout_invalidates_only_the_current_session_not_other_sessions_or_tokens(): void
    {
        $user = User::factory()->create();
        $rememberToken = $user->remember_token;
        $token = $user->createToken('existing', ['*'], now()->addHours(2));
        $firstId = $this->sessionId($this->login($user));
        $this->asStateless();
        $secondId = $this->sessionId($this->login($user));
        $this->asBrowser($firstId);

        $response = $this->postJson('/api/auth/logout')->assertNoContent();
        $anonymousId = $this->sessionId($response);
        self::assertNotSame($firstId, $anonymousId);
        self::assertSame($rememberToken, $user->refresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => $firstId]);
        $this->assertDatabaseHas('sessions', ['id' => $secondId, 'user_id' => $user->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertDatabaseMissing('sessions', ['id' => $anonymousId, 'user_id' => $user->id]);
        $this->asBrowser($anonymousId);
        $this->getJson('/api/auth/me')->assertUnauthorized();
        $this->asBrowser($secondId);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_logout_all_revokes_all_of_the_users_tokens_and_sessions_only(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $rememberToken = $user->remember_token;
        $current = $user->createToken('current', ['*'], now()->addHours(2));
        $user->createToken('second', ['*'], now()->addHours(2));
        $foreign = $other->createToken('foreign', ['*'], now()->addHours(2));
        $this->storeSession($user);
        $this->storeSession($user);
        $foreignSession = $this->storeSession($other);

        $this->postJson('/api/auth/logout-all', [], $this->bearer($current->plainTextToken))->assertNoContent();
        self::assertNotSame($rememberToken, $user->refresh()->remember_token);
        self::assertSame(0, $user->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['id' => $foreignSession]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $foreign->accessToken->id]);
        $this->asStateless();
        $this->getJson('/api/auth/me', $this->bearer($current->plainTextToken))->assertUnauthorized();
    }

    public function test_cookie_logout_all_also_invalidates_the_current_browser_session(): void
    {
        $user = User::factory()->create();
        $id = $this->sessionId($this->login($user));
        $this->storeSession($user);
        $user->createToken('other-device', ['*'], now()->addHours(2));
        $this->asBrowser($id);

        $response = $this->postJson('/api/auth/logout-all')->assertNoContent();
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        self::assertSame(0, $user->tokens()->count());
        $this->asBrowser($this->sessionId($response));
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_logout_endpoints_require_authentication(): void
    {
        $this->postJson('/api/auth/logout')->assertUnauthorized();
        $this->asStateless();
        $this->postJson('/api/auth/logout-all')->assertUnauthorized();
    }

    public function test_forgot_password_returns_the_same_generic_response_for_known_unknown_and_broker_throttled_email(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $known = $this->postJson('/api/auth/forgot-password', ['email' => ' '.strtoupper($user->email).' '])->assertOk();
        $throttled = $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'unknown@example.test'])->assertOk();

        self::assertSame($known->json(), $unknown->json());
        self::assertSame($known->json(), $throttled->json());
        Notification::assertSentToTimes($user, ResetPasswordNotification::class, 1);
        $notification = Notification::sent($user, ResetPasswordNotification::class)->sole();
        $record = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        self::assertNotSame($notification->token, $record->token);
        self::assertTrue(Hash::check($notification->token, $record->token));
        self::assertStringNotContainsString($notification->token, $known->getContent());
        self::assertStringNotContainsString($user->email, $known->getContent());
        self::assertStringNotContainsString('reset-password?', $known->getContent());
        $this->assertPrivateResponse($known);
    }

    public function test_reset_url_is_delivered_only_by_notification_and_uses_the_configured_frontend_url(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $response = $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
        $notification = Notification::sent($user, ResetPasswordNotification::class)->sole();
        $url = $notification->toMail($user)->actionUrl;
        self::assertStringStartsWith('https://frontend.example.test/reset-password?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame($notification->token, $query['token']);
        self::assertSame($user->email, $query['email']);
        self::assertStringNotContainsString($url, $response->getContent());
        self::assertArrayNotHasKey('token', $response->json('data'));
        self::assertArrayNotHasKey('url', $response->json('data'));
    }

    public function test_mail_failure_still_returns_a_generic_response_and_never_logs_email_token_or_exception_message(): void
    {
        $user = User::factory()->create();
        $broker = Mockery::mock(PasswordBroker::class);
        $broker->shouldReceive('sendResetLink')->once()->with(['email' => $user->email])
            ->andThrow(new RuntimeException('SMTP failed for '.$user->email.' secret-reset-token'));
        Password::shouldReceive('broker')->once()->andReturn($broker);
        Log::spy();

        $response = $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
        self::assertStringNotContainsString($user->email, $response->getContent());
        self::assertStringNotContainsString('secret-reset-token', $response->getContent());
        Log::shouldHaveReceived('warning')->once()->with('Не удалось отправить уведомление о сбросе пароля.', [
            'exception_type' => RuntimeException::class,
        ]);
    }

    public function test_password_reset_consumes_the_broker_token_and_revokes_all_own_sessions_tokens_and_remember_access(): void
    {
        Event::fake([PasswordReset::class]);
        $user = User::factory()->create();
        $other = User::factory()->create();
        $rememberToken = $user->remember_token;
        $first = $user->createToken('first', ['*'], now()->addHours(2));
        $user->createToken('second', ['*'], now()->addHours(2));
        $foreign = $other->createToken('foreign', ['*'], now()->addHours(2));
        $this->storeSession($user);
        $this->storeSession($user);
        $foreignSession = $this->storeSession($other);
        $resetToken = Password::broker()->createToken($user);

        $response = $this->postJson('/api/auth/reset-password', $this->resetInput($user, $resetToken))->assertOk();
        $user->refresh();
        self::assertTrue(Hash::check('new-password', $user->password));
        self::assertFalse(Hash::check('password', $user->password));
        self::assertNotSame($rememberToken, $user->remember_token);
        self::assertSame(0, $user->tokens()->count());
        self::assertFalse(Password::broker()->tokenExists($user, $resetToken));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['id' => $foreignSession]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $foreign->accessToken->id]);
        Event::assertDispatched(PasswordReset::class, fn (PasswordReset $event) => $event->user->is($user));
        self::assertStringNotContainsString($resetToken, $response->getContent());
        self::assertStringNotContainsString('new-password', $response->getContent());
        $this->assertGuest('web');
        $this->asStateless();
        $this->getJson('/api/auth/me', $this->bearer($first->plainTextToken))->assertUnauthorized();
        $this->asStateless();
        $this->getJson('/api/auth/me', $this->bearer($foreign->plainTextToken))->assertOk();
    }

    public function test_reset_token_is_single_use_and_invalid_unknown_and_reused_tokens_have_the_same_response(): void
    {
        $user = User::factory()->create();
        $token = Password::broker()->createToken($user);
        $input = $this->resetInput($user, $token);
        $this->postJson('/api/auth/reset-password', $input)->assertOk();
        $reused = $this->postJson('/api/auth/reset-password', $input)->assertUnprocessable()->assertJsonValidationErrors('token');
        $unknown = $this->postJson('/api/auth/reset-password', [...$input, 'email' => 'unknown@example.test'])->assertUnprocessable();
        $invalid = $this->postJson('/api/auth/reset-password', [...$input, 'token' => str_repeat('0', 64)])->assertUnprocessable();
        self::assertSame($reused->json(), $unknown->json());
        self::assertSame($reused->json(), $invalid->json());
        self::assertStringNotContainsString($token, $reused->getContent());
        self::assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_expired_reset_link_does_not_change_password_or_revoke_access(): void
    {
        Event::fake([PasswordReset::class]);
        $user = User::factory()->create();
        $passwordHash = $user->password;
        $access = $user->createToken('existing', ['*'], now()->addHours(2));
        $session = $this->storeSession($user);
        $token = Password::broker()->createToken($user);
        $brokerName = config('auth.defaults.passwords');
        DB::table('password_reset_tokens')->where('email', $user->email)->update([
            'created_at' => now()->subMinutes(config("auth.passwords.{$brokerName}.expire") + 1),
        ]);

        $this->postJson('/api/auth/reset-password', $this->resetInput($user, $token))
            ->assertUnprocessable()->assertJsonValidationErrors('token');
        self::assertSame($passwordHash, $user->refresh()->password);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $access->accessToken->id]);
        $this->assertDatabaseHas('sessions', ['id' => $session]);
        Event::assertNotDispatched(PasswordReset::class);
    }

    public function test_reset_in_a_browser_invalidates_the_current_session_and_does_not_log_in_automatically(): void
    {
        $user = User::factory()->create();
        $login = $this->login($user);
        $id = $this->sessionId($login);
        $token = Password::broker()->createToken($user);
        $this->asBrowser($id);

        $response = $this->postJson('/api/auth/reset-password', $this->resetInput($user, $token))->assertOk();
        self::assertNotSame($id, $this->sessionId($response));
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->asBrowser($this->sessionId($response));
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_reset_of_another_account_does_not_log_out_an_unrelated_browser_user(): void
    {
        $browserUser = User::factory()->create();
        $resetUser = User::factory()->create();
        $id = $this->sessionId($this->login($browserUser));
        $token = Password::broker()->createToken($resetUser);
        $this->asBrowser($id);

        $response = $this->postJson('/api/auth/reset-password', $this->resetInput($resetUser, $token))->assertOk();
        self::assertSame($id, $this->sessionId($response));
        $this->assertDatabaseHas('sessions', ['id' => $id, 'user_id' => $browserUser->id]);
        $this->asBrowser($id);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.id', $browserUser->id);
    }

    public function test_failed_revocation_rolls_back_password_reset_and_does_not_consume_the_reset_token(): void
    {
        Event::fake([PasswordReset::class]);
        $user = User::factory()->create();
        $oldHash = $user->password;
        $access = $user->createToken('existing', ['*'], now()->addHours(2));
        $token = Password::broker()->createToken($user);
        config(['session.table' => 'missing_session_table', 'app.debug' => true]);

        $response = $this->postJson('/api/auth/reset-password', $this->resetInput($user, $token))->assertStatus(500);
        self::assertSame($oldHash, $user->refresh()->password);
        self::assertTrue(Password::broker()->tokenExists($user, $token));
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $access->accessToken->id]);
        Event::assertNotDispatched(PasswordReset::class);
        foreach ([$token, $access->plainTextToken, $oldHash, 'new-password', 'trace', 'SQLSTATE'] as $secret) {
            self::assertStringNotContainsString($secret, $response->getContent());
        }
    }

    #[DataProvider('sessionAuthEndpoints')]
    public function test_browser_login_and_registration_require_csrf(string $path): void
    {
        $this->enforceCsrf();
        $user = User::factory()->create();
        $input = $path === '/api/auth/register' ? $this->registration() : ['email' => $user->email, 'password' => 'password'];
        $this->postJson($path, $input)->assertStatus(419);
        $this->assertGuest('web');
        $this->assertDatabaseCount('users', 1);
    }

    public static function sessionAuthEndpoints(): array
    {
        return ['login' => ['/api/auth/login'], 'registration' => ['/api/auth/register']];
    }

    public function test_browser_login_accepts_the_issued_csrf_token(): void
    {
        $this->enforceCsrf();
        $user = User::factory()->create();
        $csrf = $this->getJson('/sanctum/csrf-cookie')->assertNoContent();
        $this->asBrowser($this->sessionId($csrf));

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'], [
            'X-CSRF-TOKEN' => $csrf->getCookie('XSRF-TOKEN')->getValue(),
        ])->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_stateful_logout_requires_csrf_but_stateless_bearer_logout_does_not(): void
    {
        $user = User::factory()->create();
        $id = $this->sessionId($this->login($user));
        $access = $user->createToken('existing', ['*'], now()->addHours(2));
        $this->asBrowser($id);
        $this->enforceCsrf();

        $this->postJson('/api/auth/logout')->assertStatus(419);
        $this->assertDatabaseHas('sessions', ['id' => $id, 'user_id' => $user->id]);
        $this->asStateless();
        $this->postJson('/api/auth/logout', [], $this->bearer($access->plainTextToken))->assertNoContent();
    }

    public function test_auth_rate_limit_uses_normalized_email_and_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $email = $i % 2 === 0 ? ' RATE.USER@EXAMPLE.TEST ' : 'rate.user@example.test';
            $this->postJson('/api/auth/token', ['email' => $email, 'password' => 'wrong-password'])->assertUnauthorized();
        }

        $response = $this->postJson('/api/auth/token', ['email' => 'rate.user@example.test', 'password' => 'wrong-password'])
            ->assertStatus(429);
        self::assertTrue($response->headers->has('Retry-After'));
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_forgot_password_is_ip_rate_limited_without_account_enumeration(): void
    {
        Notification::fake();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => "missing{$i}@example.test"])->assertOk();
        }
        $this->postJson('/api/auth/forgot-password', ['email' => 'another@example.test'])->assertStatus(429);
        Notification::assertNothingSent();
    }

    #[DataProvider('invalidCredentialInputs')]
    public function test_login_and_token_validate_non_string_and_malformed_credentials_before_authentication(string $path, array $input, string $field): void
    {
        $user = User::factory()->create();
        $this->postJson($path, array_replace(['email' => $user->email, 'password' => 'password'], $input))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertGuest('web');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public static function invalidCredentialInputs(): array
    {
        $cases = [
            'email array' => [['email' => ['invalid@example.test']], 'email'],
            'email missing' => [['email' => null], 'email'],
            'email malformed' => [['email' => 'not-an-email'], 'email'],
            'password array' => [['password' => ['password']], 'password'],
            'password missing' => [['password' => null], 'password'],
            'password NUL byte' => [['password' => "aaaa\0aaa"], 'password'],
            'password byte overflow' => [['password' => str_repeat('a', 73)], 'password'],
        ];
        $result = [];
        foreach (['login', 'token'] as $endpoint) {
            foreach ($cases as $label => [$input, $field]) {
                $result[$endpoint.' '.$label] = ['/api/auth/'.$endpoint, $input, $field];
            }
        }

        return $result;
    }

    #[DataProvider('invalidRegistrationPasswords')]
    public function test_reset_password_validates_new_password_and_confirmation_without_consuming_the_link(array $input, string $field): void
    {
        $user = User::factory()->create();
        $oldHash = $user->password;
        $token = Password::broker()->createToken($user);
        $user->createToken('existing', ['*'], now()->addHours(2));
        $this->postJson('/api/auth/reset-password', array_replace($this->resetInput($user, $token), $input))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        self::assertSame($oldHash, $user->refresh()->password);
        self::assertTrue(Password::broker()->tokenExists($user, $token));
        self::assertSame(1, $user->tokens()->count());
    }

    #[DataProvider('browserResetEndpoints')]
    public function test_first_party_forgot_and_reset_requests_require_csrf(string $path): void
    {
        $user = User::factory()->create();
        $token = Password::broker()->createToken($user);
        Notification::fake();
        $this->enforceCsrf();
        $input = $path === '/api/auth/reset-password' ? $this->resetInput($user, $token) : ['email' => $user->email];

        $this->postJson($path, $input, ['Origin' => 'http://localhost'])->assertStatus(419);
        self::assertTrue(Hash::check('password', $user->refresh()->password));
        self::assertTrue(Password::broker()->tokenExists($user, $token));
        Notification::assertNothingSent();
    }

    public static function browserResetEndpoints(): array
    {
        return ['forgot' => ['/api/auth/forgot-password'], 'reset' => ['/api/auth/reset-password']];
    }

    /** @return array<string, string> */
    private function registration(): array
    {
        // Eight letters without a digit are intentionally valid under the agreed policy.
        return ['name' => 'Новый пользователь', 'email' => 'new@example.test', 'password' => 'aaaaaaaa', 'password_confirmation' => 'aaaaaaaa'];
    }

    /** @return array<string, string> */
    private function resetInput(User $user, string $token): array
    {
        return ['email' => $user->email, 'token' => $token, 'password' => 'new-password', 'password_confirmation' => 'new-password'];
    }

    private function login(User $user): TestResponse
    {
        return $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    }

    /** @return array<string, string> */
    private function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    private function storeSession(User $user): string
    {
        $id = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => base64_encode(serialize([])), 'last_activity' => now()->timestamp,
        ]);

        return $id;
    }

    private function sessionId(TestResponse $response): string
    {
        $cookie = $response->getCookie(config('session.cookie'));
        self::assertNotNull($cookie, 'A browser response must contain the session cookie.');

        return $cookie->getValue();
    }

    private function asBrowser(string $sessionId): void
    {
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->flushHeaders();
        $this->withCredentials();
        $this->withCookie(config('session.cookie'), $sessionId);
        $this->withHeader('Origin', 'http://localhost');
        $this->freshRequestState();
    }

    private function asStateless(): void
    {
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->withCredentials = false;
        $this->flushHeaders();
        $this->freshRequestState();
    }

    private function freshRequestState(): void
    {
        // PHPUnit reuses the application between HTTP calls; never let a cached
        // Sanctum user make a revoked token/session appear authenticated.
        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }

    private function enforceCsrf(): void
    {
        // Laravel skips CSRF in tests by default. Exercise the real middleware.
        foreach ([ValidateCsrfToken::class, VerifyCsrfToken::class] as $middleware) {
            $this->app->bind($middleware, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
            {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            });
        }
    }

    private function assertPrivateResponse(TestResponse $response): void
    {
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    private function assertNoSecrets(array $data): void
    {
        foreach (['password', 'password_confirmation', 'current_password', 'remember_token', 'token', 'tokens', 'personal_access_tokens'] as $field) {
            self::assertArrayNotHasKey($field, $data);
        }
    }
}
