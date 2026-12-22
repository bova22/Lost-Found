<?php

namespace App\Http\Requests\Auth;

class UpdatePasswordRequest extends AuthRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'current_password' => [...$this->credentialPasswordRules(), 'current_password:sanctum'],
            'password' => [...$this->newPasswordRules(), 'different:current_password'],
            'password_confirmation' => ['required', 'string'],
            ...$this->serverControlledRules(),
        ];
    }
}
