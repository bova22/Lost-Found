<?php

namespace Tests\Feature;

use App\Enums\ContactMethod;
use App\Enums\ItemType;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\TokenRequest;
use App\Http\Requests\Auth\UpdatePasswordRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Requests\Interactions\ModerationDecisionRequest;
use App\Http\Requests\Interactions\StoreReportRequest;
use App\Http\Requests\Interactions\StoreResponseRequest;
use App\Http\Requests\Interactions\UpdateResponseRequest;
use App\Http\Requests\Items\CatalogRequest;
use App\Http\Requests\Items\CloseItemRequest;
use App\Http\Requests\Items\MineItemsRequest;
use App\Http\Requests\Items\StoreItemRequest;
use App\Http\Requests\Items\UpdateItemRequest;
use App\Models\Item;
use App\Models\Report;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LocalizationTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        // Localization tests must never refresh a real development database.
        self::assertSame('sqlite', config('database.default'));
        self::assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    public function test_russian_is_the_selected_application_locale(): void
    {
        self::assertSame('ru', app()->getLocale());
    }

    public function test_every_stock_laravel_validation_rule_has_a_russian_translation_with_unchanged_placeholders(): void
    {
        $english = require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php');
        unset($english['custom'], $english['attributes']);

        foreach (Arr::dot($english) as $key => $source) {
            $translated = Lang::get('validation.'.$key, [], 'ru', false);
            $this->assertRussian($translated);
            self::assertNotSame('validation.'.$key, $translated, $key);
            self::assertSame($this->placeholders($source), $this->placeholders($translated), $key);
        }
    }

    public function test_actual_form_request_fields_have_russian_display_labels_without_renaming_their_keys(): void
    {
        $user = User::factory()->create();
        $attributes = Lang::get('validation.attributes', [], 'ru', false);
        $requests = [
            RegisterRequest::class, LoginRequest::class, TokenRequest::class,
            ForgotPasswordRequest::class, ResetPasswordRequest::class,
            UpdateProfileRequest::class, UpdatePasswordRequest::class,
            StoreItemRequest::class, UpdateItemRequest::class, CloseItemRequest::class,
            CatalogRequest::class, MineItemsRequest::class, StoreResponseRequest::class,
            UpdateResponseRequest::class, StoreReportRequest::class, ModerationDecisionRequest::class,
        ];

        foreach ($requests as $class) {
            $request = new $class;
            $request->setUserResolver(fn () => $user);

            foreach (array_keys($request->rules()) as $field) {
                self::assertArrayHasKey($field, $attributes, $class.' '.$field);
                $this->assertRussian($attributes[$field]);
            }
        }
    }

    public function test_native_auth_and_broker_messages_are_russian_and_keep_safe_parameter_substitution(): void
    {
        foreach (['auth', 'passwords'] as $group) {
            $english = require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/'.$group.'.php');
            foreach ($english as $key => $source) {
                $translated = Lang::get($group.'.'.$key, [], 'ru', false);
                $this->assertRussian($translated);
                self::assertSame($this->placeholders($source), $this->placeholders($translated));
            }
        }

        $throttle = Lang::get('auth.throttle', ['seconds' => 42], 'ru', false);
        self::assertStringContainsString('42', $throttle);
        self::assertStringNotContainsString(':seconds', $throttle);
        self::assertSame(Lang::get('passwords.token'), Lang::get('passwords.user'));
        self::assertStringNotContainsString('не найден', Lang::get('passwords.user'));
    }

    #[DataProvider('defaultRuleFailures')]
    public function test_default_rules_render_russian_errors_without_echoing_private_input(string $field, mixed $value, array $rules): void
    {
        $validator = Validator::make([$field => $value], [$field => $rules]);
        self::assertTrue($validator->fails());
        $errors = $validator->errors()->toArray();
        self::assertArrayHasKey($field, $errors);
        foreach ($errors[$field] as $message) {
            $this->assertRussian($message);
            self::assertDoesNotMatchRegularExpression('/:[a-z_]+/i', $message);
            self::assertStringNotContainsString('PRIVATE_SECRET', $message);
        }
    }

    public static function defaultRuleFailures(): array
    {
        return [
            'required' => ['message', null, ['required']],
            'string' => ['comment', ['PRIVATE_SECRET'], ['string']],
            'email' => ['email', 'PRIVATE_SECRET-not-an-email', ['email']],
            'integer' => ['category_id', 'PRIVATE_SECRET', ['integer']],
            'exists' => ['category_id', 987654321, ['exists:categories,id']],
            'boolean' => ['hide_item', 'PRIVATE_SECRET', ['boolean']],
            'date' => ['event_date', 'PRIVATE_SECRET', ['date']],
            'date format' => ['date_from', 'PRIVATE_SECRET', ['date_format:Y-m-d']],
            'future date' => ['event_date', '2099-01-01', ['before_or_equal:2000-01-01']],
            'time order' => ['event_time_to', '08:00', ['after_or_equal:09:00']],
            'enum' => ['type', 'PRIVATE_SECRET', [Rule::enum(ItemType::class)]],
            'contact enum' => ['preferred_contact', 'PRIVATE_SECRET', [Rule::enum(ContactMethod::class)]],
            'in' => ['direction', 'PRIVATE_SECRET', ['in:incoming,outgoing']],
            'max string' => ['title', 'PRIVATE_SECRET', ['string', 'max:3']],
            'min string' => ['title', 'ab', ['string', 'min:3']],
            'max array' => ['photos', [1, 2, 3], ['array', 'max:2']],
            'min array' => ['photos', [], ['array', 'min:1']],
            'max numeric' => ['page', 11, ['integer', 'max:10']],
            'min numeric' => ['page', 0, ['integer', 'min:1']],
            'prohibited' => ['user_id', 10, ['prohibited']],
            'missing' => ['path', 'PRIVATE_SECRET', ['missing']],
            'file' => ['photos', 'PRIVATE_SECRET', ['file']],
            'confirmed' => ['password', 'PRIVATE_SECRET', ['confirmed']],
        ];
    }

    public function test_unique_email_error_is_russian_and_does_not_include_the_email_address(): void
    {
        $user = User::factory()->create(['email' => 'private.contact@example.test']);
        $validator = Validator::make(['email' => $user->email], ['email' => ['unique:users,email']]);
        self::assertTrue($validator->fails());
        $message = $validator->errors()->first('email');
        $this->assertRussian($message);
        self::assertStringNotContainsString($user->email, $message);
    }

    public function test_native_photo_rules_are_russian_and_do_not_expose_original_filenames_or_temporary_paths(): void
    {
        $file = UploadedFile::fake()->createWithContent('PRIVATE_SECRET-contact.txt', 'private.contact@example.test');
        $validator = Validator::make(['photos' => [$file]], [
            'photos.*' => ['file', 'image', 'mimes:jpeg,png,webp', 'extensions:jpeg,png,webp'],
        ]);
        self::assertTrue($validator->fails());
        self::assertArrayHasKey('photos.0', $validator->errors()->toArray());
        foreach ($validator->errors()->get('photos.0') as $message) {
            $this->assertRussian($message);
            self::assertStringContainsString('фотография', $message);
            self::assertStringNotContainsString($file->getClientOriginalName(), $message);
            self::assertStringNotContainsString($file->getPathname(), $message);
            self::assertStringNotContainsString('private.contact@example.test', $message);
        }
    }

    public function test_native_photo_dimensions_and_file_size_messages_are_russian(): void
    {
        $wide = UploadedFile::fake()->image('PRIVATE_SECRET-wide.png', 6001, 1);
        $dimensions = Validator::make(['photos' => [$wide]], ['photos.*' => [Rule::dimensions()->maxWidth(6000)->maxHeight(6000)]]);
        self::assertTrue($dimensions->fails());
        $this->assertRussian($dimensions->errors()->first('photos.0'));
        self::assertStringNotContainsString($wide->getClientOriginalName(), $dimensions->errors()->first('photos.0'));

        $large = UploadedFile::fake()->image('PRIVATE_SECRET-large.png', 1, 1)->size(5121);
        $size = Validator::make(['photos' => [$large]], ['photos.*' => ['max:5120']]);
        self::assertTrue($size->fails());
        $message = $size->errors()->first('photos.0');
        $this->assertRussian($message);
        self::assertStringContainsString('5120', $message);
        self::assertStringContainsString('КБ', $message);
    }

    public function test_auth_validation_errors_keep_english_keys_and_russian_values(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => ['PRIVATE_SECRET'], 'email' => 'PRIVATE_SECRET',
            'password' => 'short', 'password_confirmation' => 'mismatch',
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'password']);
        $this->assertRussianApiErrors($response);
        self::assertStringNotContainsString('PRIVATE_SECRET', $response->getContent());
    }

    #[DataProvider('responseInputs')]
    public function test_response_request_default_errors_are_russian_and_preserve_machine_keys(array $input, array $fields): void
    {
        $item = Item::factory()->published()->create();
        Sanctum::actingAs(User::factory()->create());
        $response = $this->postJson('/api/items/'.$item->id.'/responses', $input)
            ->assertUnprocessable()->assertJsonValidationErrors($fields);
        $this->assertRussianApiErrors($response);
        self::assertStringNotContainsString('PRIVATE_SECRET', $response->getContent());
        self::assertArrayNotHasKey('сообщение отклика', $response->json('errors'));
    }

    public static function responseInputs(): array
    {
        return [
            'required' => [[], ['message']],
            'string' => [['message' => ['PRIVATE_SECRET']], ['message']],
            'length' => [['message' => str_repeat('PRIVATE_SECRET', 100)], ['message']],
            'server fields' => [['message' => 'PRIVATE_SECRET', 'responder_id' => 999, 'status' => 'accepted'], ['responder_id', 'status']],
        ];
    }

    public function test_report_enum_and_comment_errors_are_russian(): void
    {
        $item = Item::factory()->published()->create();
        Sanctum::actingAs(User::factory()->create());
        $response = $this->postJson('/api/items/'.$item->id.'/reports', [
            'reason' => 'PRIVATE_SECRET', 'comment' => ['PRIVATE_SECRET'], 'moderator_id' => 999,
        ])->assertUnprocessable()->assertJsonValidationErrors(['reason', 'comment', 'moderator_id']);
        $this->assertRussianApiErrors($response);
        self::assertStringNotContainsString('PRIVATE_SECRET', $response->getContent());
    }

    public function test_moderation_required_and_boolean_errors_are_russian(): void
    {
        $report = Report::factory()->create();
        Sanctum::actingAs(User::factory()->moderator()->create());
        $response = $this->patchJson('/api/moderation/reports/'.$report->id, ['status' => 'resolved', 'hide_item' => 'PRIVATE_SECRET'])
            ->assertUnprocessable()->assertJsonValidationErrors(['moderator_note', 'hide_item']);
        $this->assertRussianApiErrors($response);
    }

    public function test_inline_controller_filter_validation_uses_the_russian_language_catalog(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $response = $this->getJson('/api/me/responses?direction=PRIVATE_SECRET&status=PRIVATE_SECRET&page=0')
            ->assertUnprocessable()->assertJsonValidationErrors(['direction', 'status', 'page']);
        $this->assertRussianApiErrors($response);
        self::assertStringNotContainsString('PRIVATE_SECRET', $response->getContent());
    }

    public function test_item_enum_file_and_custom_time_order_errors_are_russian(): void
    {
        $item = Item::factory()->draft()->create();
        Sanctum::actingAs($item->user);
        $file = UploadedFile::fake()->createWithContent('PRIVATE_SECRET-contact.txt', 'private.contact@example.test');
        $response = $this->post('/api/items/'.$item->id, [
            '_method' => 'PATCH', 'type' => 'PRIVATE_SECRET', 'event_time_from' => '15:00', 'event_time_to' => '14:00', 'photos' => [$file],
        ])->assertUnprocessable()->assertJsonValidationErrors(['type', 'event_time_to', 'photos.0']);
        $this->assertRussianApiErrors($response);
        self::assertStringNotContainsString($file->getClientOriginalName(), $response->getContent());
        self::assertStringNotContainsString($file->getPathname(), $response->getContent());
    }

    public function test_notification_json_catalog_is_valid_and_preserves_native_keys_and_placeholders(): void
    {
        $catalog = json_decode(file_get_contents(lang_path('ru.json')), true, 512, JSON_THROW_ON_ERROR);
        $keys = [
            'Reset Password Notification',
            'You are receiving this email because we received a password reset request for your account.',
            'Reset Password',
            'This password reset link will expire in :count minutes.',
            'If you did not request a password reset, no further action is required.',
            'Hello!', 'Whoops!', 'Regards,',
            "If you're having trouble clicking the \":actionText\" button, copy and paste the URL below\ninto your web browser:",
            'All rights reserved.',
        ];
        self::assertCount(count($keys), $catalog);
        foreach ($keys as $key) {
            self::assertArrayHasKey($key, $catalog);
            $this->assertRussian($catalog[$key]);
            self::assertSame($this->placeholders($key), $this->placeholders($catalog[$key]));
        }
    }

    public function test_native_password_reset_email_subject_body_button_and_footer_are_russian(): void
    {
        config(['minskfound.frontend_url' => 'https://frontend.example.test']);
        $user = User::factory()->create();
        $notification = new ResetPasswordNotification('PRIVATE_SECRET');
        $mail = $notification->toMail($user);
        $this->assertRussian($mail->subject);
        self::assertSame('Сбросить пароль', $mail->actionText);
        foreach (array_merge($mail->introLines, $mail->outroLines) as $line) {
            $this->assertRussian($line);
        }
        $broker = config('auth.defaults.passwords');
        self::assertStringContainsString((string) config('auth.passwords.'.$broker.'.expire'), implode(' ', $mail->outroLines));
        self::assertStringStartsWith('https://frontend.example.test/reset-password?', $mail->actionUrl);
        parse_str(parse_url($mail->actionUrl, PHP_URL_QUERY), $query);
        self::assertSame('PRIVATE_SECRET', $query['token']);
        self::assertSame($user->email, $query['email']);

        $html = $mail->render()->toHtml();
        foreach (['Здравствуйте!', 'С уважением,', 'Все права защищены.', 'Если кнопка'] as $translated) {
            self::assertStringContainsString($translated, $html);
        }
        foreach (['Reset Password Notification', 'Hello!', 'Regards,', 'All rights reserved.', ':count', ':actionText'] as $untranslated) {
            self::assertStringNotContainsString($untranslated, $html);
        }
    }

    public function test_native_reset_notification_still_does_not_expose_its_secret_in_the_generic_api_response(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $response = $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
        $notification = Notification::sent($user, ResetPasswordNotification::class)->sole();
        $this->assertRussian($notification->toMail($user)->subject);
        self::assertStringNotContainsString($notification->token, $response->getContent());
        self::assertStringNotContainsString($user->email, $response->getContent());
        self::assertArrayNotHasKey('token', $response->json('data'));
        self::assertArrayNotHasKey('url', $response->json('data'));
    }

    private function assertRussianApiErrors(TestResponse $response): void
    {
        self::assertEqualsCanonicalizing(['message', 'errors'], array_keys($response->json()));
        $this->assertRussian($response->json('message'));
        foreach ($response->json('errors') as $field => $messages) {
            self::assertMatchesRegularExpression('/\A[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)*\z/', $field);
            foreach ($messages as $message) {
                $this->assertRussian($message);
            }
        }
    }

    private function assertRussian(string $message): void
    {
        self::assertMatchesRegularExpression('/[А-Яа-яЁё]/u', $message);
        self::assertDoesNotMatchRegularExpression('/\b(?:The|must|field|required|selected|invalid|confirmation|credentials)\b/i', $message);
    }

    /** @return list<string> */
    private function placeholders(string $message): array
    {
        preg_match_all('/:[a-z_][a-z0-9_]*/i', $message, $matches);
        $placeholders = array_values(array_unique($matches[0]));
        sort($placeholders);

        return $placeholders;
    }
}
