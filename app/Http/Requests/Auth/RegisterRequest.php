<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RegisterRequest extends AuthRequest
{
    public function rules(): array
    {
        return [
            'name' => ['bail', 'required', 'string', 'max:120'],
            'email' => ['bail', 'required', 'string', 'email:rfc', 'max:254', Rule::unique(User::class, 'email')],
            'password' => $this->newPasswordRules(),
            'password_confirmation' => ['required', 'string'],
            ...$this->contactRules(),
            ...$this->serverControlledRules(),
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            foreach ($this->selectedContactErrors($this->only(['phone', 'telegram', 'preferred_contact'])) as $field => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
        }];
    }
}
