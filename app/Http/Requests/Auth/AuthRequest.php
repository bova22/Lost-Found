<?php

namespace App\Http\Requests\Auth;

use App\Enums\ContactMethod;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Password;

abstract class AuthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['name', 'email', 'phone', 'telegram', 'device_name'] as $field) {
            if ($this->exists($field) && is_string($this->input($field))) {
                $value = trim($this->input($field));
                $normalized[$field] = $field === 'email' ? mb_strtolower($value, 'UTF-8') : $value;
            }
        }

        $this->merge($normalized);
    }

    /** @return array<string, mixed> */
    protected function serverControlledRules(): array
    {
        return [
            'id' => ['prohibited'],
            'user_id' => ['prohibited'],
            'role' => ['prohibited'],
            'email_verified_at' => ['prohibited'],
            'remember_token' => ['prohibited'],
            'created_at' => ['prohibited'],
            'updated_at' => ['prohibited'],
        ];
    }

    /** @return array<int, mixed> */
    protected function credentialPasswordRules(): array
    {
        return ['bail', 'required', 'string', 'max:72', $this->passwordByteLimit()];
    }

    /** @return array<int, mixed> */
    protected function newPasswordRules(): array
    {
        return [
            'bail',
            'required',
            'string',
            'max:72',
            $this->passwordByteLimit(),
            Password::min(8),
            'confirmed',
        ];
    }

    protected function passwordByteLimit(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            // Bcrypt cannot hash NUL bytes and truncates at 72 bytes.
            if (is_string($value) && str_contains($value, "\0")) {
                $fail('Пароль не должен содержать нулевые байты.');

                return;
            }

            if (is_string($value) && strlen($value) > 72) {
                $fail('Пароль должен занимать не более 72 байт.');
            }
        };
    }

    /** @return array<string, array<int, mixed>> */
    protected function contactRules(): array
    {
        return [
            'phone' => [
                'bail', 'sometimes', 'nullable', 'string', 'min:7', 'max:30',
                'regex:/\A\+?[0-9 ()-]+\z/',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && preg_match_all('/[0-9]/', $value) < 7) {
                        $fail('Номер телефона должен содержать не менее 7 цифр.');
                    }
                },
            ],
            'telegram' => ['bail', 'sometimes', 'nullable', 'string', 'regex:/\A[A-Za-z0-9_]{5,32}\z/'],
            'preferred_contact' => ['bail', 'sometimes', 'required', new Enum(ContactMethod::class)],
        ];
    }

    /**
     * Validate the complete (not just PATCH) contact state.
     *
     * @param array<string, mixed> $profile
     * @return array<string, list<string>>
     */
    protected function selectedContactErrors(array $profile): array
    {
        $value = $profile['preferred_contact'] ?? ContactMethod::Email;
        $method = $value instanceof ContactMethod ? $value : (is_string($value) ? ContactMethod::tryFrom($value) : null);
        $field = match ($method) {
            ContactMethod::Phone => 'phone',
            ContactMethod::Telegram => 'telegram',
            default => null,
        };

        if ($field !== null && blank($profile[$field] ?? null)) {
            return [$field => ['Заполните контакт, выбранный основным способом связи.']];
        }

        return [];
    }

    public function messages(): array
    {
        return [
            'required' => 'Поле «:attribute» обязательно.',
            'string' => 'Поле «:attribute» должно быть строкой.',
            'email' => 'Укажите корректный email.',
            'unique' => 'Этот email уже используется.',
            'confirmed' => 'Подтверждение пароля не совпадает.',
            'min.string' => 'Поле «:attribute» должно содержать не менее :min символов.',
            'max.string' => 'Поле «:attribute» должно содержать не более :max символов.',
            'regex' => 'Поле «:attribute» имеет недопустимый формат.',
            'phone.regex' => 'Телефон может содержать только цифры, пробелы, скобки, дефисы и один знак + в начале.',
            'telegram.regex' => 'Укажите Telegram username без @: от 5 до 32 латинских букв, цифр или подчёркиваний.',
            'prohibited' => 'Поле «:attribute» нельзя задавать в этом запросе.',
            'current_password' => 'Текущий пароль неверен.',
            'different' => 'Новый пароль должен отличаться от текущего.',
            Enum::class => 'Выберите допустимый способ связи: email, phone или telegram.',
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'имя',
            'email' => 'email',
            'password' => 'пароль',
            'password_confirmation' => 'подтверждение пароля',
            'current_password' => 'текущий пароль',
            'phone' => 'телефон',
            'telegram' => 'Telegram',
            'preferred_contact' => 'способ связи',
            'device_name' => 'название устройства',
            'token' => 'токен сброса пароля',
            'role' => 'роль',
        ];
    }
}
