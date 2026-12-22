<?php

namespace Tests\Feature;

use App\Enums\ContactMethod;
use App\Enums\ItemStatus;
use App\Enums\Role;
use App\Models\Item;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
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
        ]);
        $this->freshRequestState();
    }

    public function test_profile_and_password_updates_require_authentication(): void
    {
        $this->patchJson('/api/me/profile', ['name' => 'Новое имя'])->assertUnauthorized();
        $this->asStateless();
        $this->patchJson('/api/me/password', $this->passwordInput())->assertUnauthorized();
    }

    public function test_profile_updates_only_the_authenticated_users_editable_fields(): void
    {
        $user = User::factory()->moderator()->create();
        $other = User::factory()->create();
        $oldHash = $user->password;
        $token = $this->token($user);

        $response = $this->patchJson('/api/me/profile', [
            'name' => '  Обновлённое имя  ',
            'phone' => '+375 (29) 123-45-67',
            'telegram' => 'updated_user',
            'preferred_contact' => 'telegram',
        ], $this->bearer($token))->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.name', 'Обновлённое имя')
            ->assertJsonPath('data.phone', '+375 (29) 123-45-67')
            ->assertJsonPath('data.telegram', 'updated_user')
            ->assertJsonPath('data.preferred_contact', 'telegram')
            ->assertJsonPath('data.role', 'moderator');

        self::assertSame(Role::Moderator, $user->refresh()->role);
        self::assertSame(ContactMethod::Telegram, $user->preferred_contact);
        self::assertSame($oldHash, $user->password);
        self::assertSame($other->name, $other->refresh()->name);
        $this->assertNoSecrets($response->json('data'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_unused_optional_contacts_can_be_cleared_when_email_is_selected(): void
    {
        $user = User::factory()->create(['phone' => '+375 29 123-45-67', 'telegram' => 'old_user']);
        $this->patchJson('/api/me/profile', ['phone' => null, 'telegram' => null], $this->bearer($this->token($user)))
            ->assertOk()->assertJsonPath('data.phone', null)->assertJsonPath('data.telegram', null);
        self::assertNull($user->refresh()->phone);
        self::assertNull($user->telegram);
    }

    #[DataProvider('contactMethods')]
    public function test_partial_update_can_select_an_existing_contact(string $field, string $method, string $value): void
    {
        $user = User::factory()->create([$field => $value]);
        $this->patchJson('/api/me/profile', ['preferred_contact' => $method], $this->bearer($this->token($user)))
            ->assertOk()->assertJsonPath('data.preferred_contact', $method);
    }

    #[DataProvider('contactMethods')]
    public function test_selected_contact_cannot_be_empty(string $field, string $method, string $value): void
    {
        $user = User::factory()->create();
        $this->patchJson('/api/me/profile', ['preferred_contact' => $method], $this->bearer($this->token($user)))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        self::assertSame(ContactMethod::Email, $user->refresh()->preferred_contact);
    }

    public static function contactMethods(): array
    {
        return [
            'phone' => ['phone', 'phone', '+375 29 123-45-67'],
            'telegram' => ['telegram', 'telegram', 'contact_user'],
        ];
    }

    public function test_selected_contact_can_only_be_cleared_in_the_same_patch_as_switching_preference(): void
    {
        $user = User::factory()->withPhone()->create();
        $token = $this->token($user);
        $this->patchJson('/api/me/profile', ['phone' => null], $this->bearer($token))
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->asStateless();
        $this->patchJson('/api/me/profile', ['phone' => null, 'preferred_contact' => 'email'], $this->bearer($token))
            ->assertOk()->assertJsonPath('data.phone', null)->assertJsonPath('data.preferred_contact', 'email');
    }

    #[DataProvider('contactMethods')]
    public function test_contact_used_by_an_own_published_item_cannot_be_removed_even_when_preference_changes(string $field, string $method, string $value): void
    {
        $user = User::factory()->create([$field => $value, 'preferred_contact' => $method]);
        Item::factory()->for($user)->published()->create(['contact_method' => $method]);

        $this->patchJson('/api/me/profile', [$field => null, 'preferred_contact' => 'email'], $this->bearer($this->token($user)))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        self::assertSame($value, $user->refresh()->getAttribute($field));
        self::assertSame($method, $user->preferred_contact->value);
    }

    #[DataProvider('inactiveItemStatuses')]
    public function test_closed_hidden_draft_and_deleted_items_do_not_prevent_clearing_an_unused_contact(string $status): void
    {
        $user = User::factory()->create(['phone' => '+375 29 123-45-67']);
        $item = Item::factory()->for($user)->create([
            'contact_method' => ContactMethod::Phone,
            'status' => $status === 'deleted' ? ItemStatus::Published : ItemStatus::from($status),
        ]);
        if ($status === 'deleted') {
            $item->delete();
        }

        $this->patchJson('/api/me/profile', ['phone' => null], $this->bearer($this->token($user)))
            ->assertOk()->assertJsonPath('data.phone', null);
    }

    public static function inactiveItemStatuses(): array
    {
        return ['closed' => ['closed'], 'hidden' => ['hidden'], 'draft' => ['draft'], 'soft deleted' => ['deleted']];
    }

    public function test_other_owners_published_items_do_not_prevent_contact_removal(): void
    {
        $user = User::factory()->create(['phone' => '+375 29 123-45-67']);
        $other = User::factory()->withPhone()->create();
        Item::factory()->for($other)->published()->create(['contact_method' => ContactMethod::Phone]);

        $this->patchJson('/api/me/profile', ['phone' => null], $this->bearer($this->token($user)))
            ->assertOk()->assertJsonPath('data.phone', null);
    }

    #[DataProvider('invalidProfileContacts')]
    public function test_phone_telegram_and_contact_method_formats_are_validated(string $field, mixed $value): void
    {
        $user = User::factory()->create();
        $this->patchJson('/api/me/profile', [$field => $value], $this->bearer($this->token($user)))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public static function invalidProfileContacts(): array
    {
        return [
            'phone letters' => ['phone', '+375 call me'],
            'phone short' => ['phone', '123456'],
            'phone too long' => ['phone', str_repeat('1', 31)],
            'phone internal plus' => ['phone', '+375+291234567'],
            'phone too few digits' => ['phone', '1 (   ) 2'],
            'phone array' => ['phone', ['+375291234567']],
            'telegram with @' => ['telegram', '@valid_user'],
            'telegram too short' => ['telegram', 'abcd'],
            'telegram too long' => ['telegram', str_repeat('a', 33)],
            'telegram unicode' => ['telegram', 'пользователь'],
            'telegram URL' => ['telegram', 'https://t.me/user'],
            'unknown preference' => ['preferred_contact', 'sms'],
            'null preference' => ['preferred_contact', null],
        ];
    }

    #[DataProvider('serverOwnedProfileFields')]
    public function test_profile_cannot_change_role_identity_password_or_audit_fields(string $field, mixed $value): void
    {
        $user = User::factory()->create();
        $oldHash = $user->password;
        $oldRole = $user->role;
        $this->patchJson('/api/me/profile', [$field => $value], $this->bearer($this->token($user)))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        self::assertSame($oldHash, $user->refresh()->password);
        self::assertSame($oldRole, $user->role);
    }

    public static function serverOwnedProfileFields(): array
    {
        return [
            'role' => ['role', 'admin'],
            'identity' => ['id', 1000],
            'ownership' => ['user_id', 1000],
            'password' => ['password', 'bypass-password'],
            'verification' => ['email_verified_at', '2026-01-01T00:00:00Z'],
            'remember' => ['remember_token', 'chosen-token'],
        ];
    }

    public function test_profile_validates_name_and_email_and_accepts_the_schema_name_limit(): void
    {
        $user = User::factory()->create();
        $token = $this->token($user);
        $this->patchJson('/api/me/profile', ['name' => '', 'email' => 'not-an-email'], $this->bearer($token))
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'email']);
        $this->asStateless();
        $this->patchJson('/api/me/profile', ['name' => str_repeat('я', 120)], $this->bearer($token))
            ->assertOk()->assertJsonPath('data.name', str_repeat('я', 120));
        $this->asStateless();
        $this->patchJson('/api/me/profile', ['name' => str_repeat('я', 121)], $this->bearer($token))
            ->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_profile_email_uniqueness_is_case_insensitive_and_ignores_only_the_authenticated_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create(['email' => 'taken@example.test']);
        $this->patchJson('/api/me/profile', ['email' => strtoupper($other->email), 'current_password' => 'password'], $this->bearer($this->token($user)))
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        self::assertNotSame($other->email, $user->refresh()->email);
    }

    public function test_normalized_unchanged_email_does_not_require_current_password_or_clear_verification(): void
    {
        $user = User::factory()->create();
        $verification = $user->email_verified_at;
        $reset = Password::broker()->createToken($user);
        $this->patchJson('/api/me/profile', ['email' => ' '.strtoupper($user->email).' '], $this->bearer($this->token($user)))
            ->assertOk()->assertJsonPath('data.email', $user->email);
        self::assertTrue($verification->equalTo($user->refresh()->email_verified_at));
        self::assertTrue(Password::broker()->tokenExists($user, $reset));
    }

    #[DataProvider('invalidCurrentPasswords')]
    public function test_real_email_change_requires_the_correct_current_password(mixed $password): void
    {
        $user = User::factory()->create();
        $oldEmail = $user->email;
        $reset = Password::broker()->createToken($user);
        $this->patchJson('/api/me/profile', ['email' => 'changed@example.test', 'current_password' => $password], $this->bearer($this->token($user)))
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        self::assertSame($oldEmail, $user->refresh()->email);
        self::assertTrue(Password::broker()->tokenExists($user, $reset));
    }

    public static function invalidCurrentPasswords(): array
    {
        return ['missing' => [null], 'wrong' => ['wrong-password']];
    }

    public function test_email_change_is_normalized_clears_verification_and_invalidates_old_and_new_reset_links(): void
    {
        $user = User::factory()->create();
        $oldEmail = $user->email;
        Password::broker()->createToken($user);
        $newIdentity = clone $user;
        $newIdentity->email = 'changed@example.test';
        Password::broker()->createToken($newIdentity);
        $token = $this->token($user);

        $this->patchJson('/api/me/profile', ['email' => ' CHANGED@EXAMPLE.TEST ', 'current_password' => 'password'], $this->bearer($token))
            ->assertOk()->assertJsonPath('data.email', 'changed@example.test');
        self::assertSame('changed@example.test', $user->refresh()->email);
        self::assertNull($user->email_verified_at);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $oldEmail]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->asStateless();
        $this->getJson('/api/auth/me', $this->bearer($token))->assertOk()->assertJsonPath('data.email', 'changed@example.test');
    }

    #[DataProvider('invalidCurrentPasswords')]
    public function test_password_change_requires_current_password_and_preserves_access_on_failure(mixed $password): void
    {
        $user = User::factory()->create();
        $oldHash = $user->password;
        $token = $this->token($user);
        $session = $this->storeSession($user);
        $reset = Password::broker()->createToken($user);

        $this->patchJson('/api/me/password', [...$this->passwordInput(), 'current_password' => $password], $this->bearer($token))
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        self::assertSame($oldHash, $user->refresh()->password);
        self::assertSame(1, $user->tokens()->count());
        $this->assertDatabaseHas('sessions', ['id' => $session]);
        self::assertTrue(Password::broker()->tokenExists($user, $reset));
    }

    public function test_password_change_revokes_every_own_token_session_and_reset_link_but_not_other_users_access(): void
    {
        Event::fake([PasswordReset::class]);
        $user = User::factory()->create();
        $other = User::factory()->create();
        $remember = $user->remember_token;
        $current = $this->token($user);
        $second = $this->token($user);
        $foreign = $this->token($other);
        $this->storeSession($user);
        $this->storeSession($user);
        $foreignSession = $this->storeSession($other);
        Password::broker()->createToken($user);

        $response = $this->patchJson('/api/me/password', $this->passwordInput(), $this->bearer($current))->assertOk();
        self::assertTrue(Hash::check('new-password', $user->refresh()->password));
        self::assertFalse(Hash::check('password', $user->password));
        self::assertNotSame($remember, $user->remember_token);
        self::assertSame(0, $user->tokens()->count());
        self::assertSame(1, $other->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['id' => $foreignSession]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        Event::assertDispatched(PasswordReset::class, fn (PasswordReset $event) => $event->user->is($user));
        self::assertStringNotContainsString('new-password', $response->getContent());
        self::assertStringNotContainsString($current, $response->getContent());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        foreach ([$current, $second] as $revoked) {
            $this->asStateless();
            $this->getJson('/api/auth/me', $this->bearer($revoked))->assertUnauthorized();
        }
        $this->asStateless();
        $this->getJson('/api/auth/me', $this->bearer($foreign))->assertOk();
        $this->asStateless();
        $this->postJson('/api/auth/token', ['email' => $user->email, 'password' => 'password'])->assertUnauthorized();
        $this->asStateless();
        $this->postJson('/api/auth/token', ['email' => $user->email, 'password' => 'new-password'])
            ->assertOk()->assertJsonPath('data.user.id', $user->id);
    }

    public function test_browser_password_change_invalidates_the_current_cookie_session_and_rotates_csrf(): void
    {
        $user = User::factory()->create();
        $login = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $id = $this->sessionId($login);
        $oldCsrf = $login->getCookie('XSRF-TOKEN')->getValue();
        $this->token($user);
        $this->storeSession($user);
        $this->asBrowser($id);

        $response = $this->patchJson('/api/me/password', $this->passwordInput())->assertOk();
        self::assertNotSame($id, $this->sessionId($response));
        self::assertNotSame($oldCsrf, $response->getCookie('XSRF-TOKEN')->getValue());
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        self::assertSame(0, $user->tokens()->count());
        $this->asBrowser($this->sessionId($response));
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    #[DataProvider('invalidNewPasswords')]
    public function test_new_password_validation_does_not_revoke_existing_access(array $input, string $field): void
    {
        $user = User::factory()->create();
        $oldHash = $user->password;
        $this->patchJson('/api/me/password', array_replace($this->passwordInput(), $input), $this->bearer($this->token($user)))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        self::assertSame($oldHash, $user->refresh()->password);
        self::assertSame(1, $user->tokens()->count());
    }

    public static function invalidNewPasswords(): array
    {
        return [
            'short' => [['password' => '1234567', 'password_confirmation' => '1234567'], 'password'],
            'mismatch' => [['password_confirmation' => 'different-password'], 'password'],
            'confirmation missing' => [['password_confirmation' => null], 'password_confirmation'],
            'same password' => [['password' => 'password', 'password_confirmation' => 'password'], 'password'],
            'UTF-8 byte overflow' => [['password' => str_repeat('я', 37), 'password_confirmation' => str_repeat('я', 37)], 'password'],
            'bcrypt NUL byte' => [['password' => "aaaa\0aaa", 'password_confirmation' => "aaaa\0aaa"], 'password'],
        ];
    }

    public function test_revocation_failure_rolls_back_password_tokens_remember_token_and_pending_reset_link(): void
    {
        Event::fake([PasswordReset::class]);
        $user = User::factory()->create();
        $oldHash = $user->password;
        $remember = $user->remember_token;
        $token = $this->token($user);
        $reset = Password::broker()->createToken($user);
        config(['session.table' => 'missing_session_table', 'app.debug' => true]);

        $response = $this->patchJson('/api/me/password', $this->passwordInput(), $this->bearer($token))->assertStatus(500);
        self::assertSame($oldHash, $user->refresh()->password);
        self::assertSame($remember, $user->remember_token);
        self::assertSame(1, $user->tokens()->count());
        self::assertTrue(Password::broker()->tokenExists($user, $reset));
        Event::assertNotDispatched(PasswordReset::class);
        foreach ([$token, $reset, $oldHash, 'new-password', 'trace', 'SQLSTATE'] as $secret) {
            self::assertStringNotContainsString($secret, $response->getContent());
        }
    }

    public function test_contact_validation_is_repeated_against_the_freshly_locked_user_not_a_stale_auth_snapshot(): void
    {
        $user = User::factory()->create(['phone' => '+375 29 123-45-67']);
        Sanctum::actingAs($user);
        // Deliberately retain a stale authenticated snapshot; the live row now
        // requires phone, as another concurrent profile update could have done.
        User::query()->whereKey($user->id)->update(['preferred_contact' => 'phone']);

        $this->patchJson('/api/me/profile', ['phone' => null])->assertUnprocessable()->assertJsonValidationErrors('phone');
        self::assertSame('+375 29 123-45-67', $user->refresh()->phone);
        self::assertSame(ContactMethod::Phone, $user->preferred_contact);
    }

    public function test_current_password_is_rechecked_after_locking_to_reject_a_stale_authenticated_password(): void
    {
        $user = User::factory()->create();
        $this->token($user);
        Sanctum::actingAs($user);
        User::query()->whereKey($user->id)->update(['password' => Hash::make('concurrently-changed-password')]);

        $this->patchJson('/api/me/password', $this->passwordInput())
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        self::assertTrue(Hash::check('concurrently-changed-password', $user->refresh()->password));
        self::assertSame(1, $user->tokens()->count());
    }

    public function test_an_in_flight_stale_session_cannot_authenticate_after_password_change(): void
    {
        $user = User::factory()->create();
        $login = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $id = $this->sessionId($login);
        $oldSession = (array) DB::table('sessions')->where('id', $id)->first();
        $token = $this->token($user);
        $this->asStateless();
        $this->patchJson('/api/me/password', $this->passwordInput(), $this->bearer($token))->assertOk();

        // Model a response that persisted its old session after revocation.
        DB::table('sessions')->insert($oldSession);
        $this->asBrowser($id);
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    #[DataProvider('protectedBrowserUpdates')]
    public function test_browser_profile_and_password_mutations_require_csrf(string $path, array $input): void
    {
        $user = User::factory()->create();
        $id = $this->sessionId($this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk());
        $this->asBrowser($id);
        $this->enforceCsrf();
        $this->patchJson($path, $input)->assertStatus(419);
        self::assertTrue(Hash::check('password', $user->refresh()->password));
        $this->assertDatabaseHas('sessions', ['id' => $id, 'user_id' => $user->id]);
    }

    public static function protectedBrowserUpdates(): array
    {
        return [
            'profile' => ['/api/me/profile', ['name' => 'CSRF bypass']],
            'password' => ['/api/me/password', ['current_password' => 'password', 'password' => 'new-password', 'password_confirmation' => 'new-password']],
        ];
    }

    /** @return array<string, string> */
    private function passwordInput(): array
    {
        return ['current_password' => 'password', 'password' => 'new-password', 'password_confirmation' => 'new-password'];
    }

    private function token(User $user): string
    {
        return $user->createToken('test', ['*'], now()->addHours(2))->plainTextToken;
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
        self::assertNotNull($cookie);

        return $cookie->getValue();
    }

    private function asBrowser(string $id): void
    {
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->flushHeaders();
        $this->withCredentials();
        $this->withCookie(config('session.cookie'), $id);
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
        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }

    private function enforceCsrf(): void
    {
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

    private function assertNoSecrets(array $data): void
    {
        foreach (['password', 'current_password', 'password_confirmation', 'remember_token', 'token', 'tokens'] as $field) {
            self::assertArrayNotHasKey($field, $data);
        }
    }
}
