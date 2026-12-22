<?php

namespace App\Http\Requests\Auth;

use App\Enums\ContactMethod;
use App\Enums\ItemStatus;
use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProfileRequest extends AuthRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    public function rules(): array
    {
        $email = $this->input('email');
        $emailChanges = is_string($email) && $email !== $this->user()?->email;

        return [
            'name' => ['bail', 'sometimes', 'required', 'string', 'max:120'],
            'email' => ['bail', 'sometimes', 'required', 'string', 'email:rfc', 'max:254', Rule::unique(User::class, 'email')->ignore($this->user())],
            ...$this->contactRules(),
            'current_password' => ['bail', Rule::requiredIf($emailChanges), 'nullable', 'string', 'max:72', $this->passwordByteLimit(), 'current_password:sanctum'],
            'password' => ['prohibited'],
            'password_confirmation' => ['prohibited'],
            ...$this->serverControlledRules(),
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! ($this->user() instanceof User)) {
                return;
            }

            foreach ($this->contactErrors($this->user(), $this->only(['phone', 'telegram', 'preferred_contact'])) as $field => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
        }];
    }

    /**
     * The controller repeats this check on a freshly locked User, so concurrent
     * item publication and profile changes use the same User-row mutex.
     *
     * @param array<string, mixed> $data
     * @return array<string, list<string>>
     */
    public function contactErrors(User $user, array $data): array
    {
        $profile = array_replace([
            'phone' => $user->phone,
            'telegram' => $user->telegram,
            'preferred_contact' => $user->preferred_contact,
        ], $data);
        $errors = $this->selectedContactErrors($profile);

        foreach (['phone' => ContactMethod::Phone, 'telegram' => ContactMethod::Telegram] as $field => $method) {
            if (array_key_exists($field, $data) && blank($data[$field]) && $user->items()
                ->where('status', ItemStatus::Published->value)
                ->where('contact_method', $method->value)
                ->exists()) {
                $errors[$field][] = 'Нельзя удалить контакт, используемый в опубликованном объявлении. Сначала измените способ связи или закройте объявление.';
            }
        }

        return $errors;
    }
}
