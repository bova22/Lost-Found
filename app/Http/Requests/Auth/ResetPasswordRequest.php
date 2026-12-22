<?php

namespace App\Http\Requests\Auth;

class ResetPasswordRequest extends AuthRequest
{
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'email:rfc', 'max:254'],
            'token' => ['bail', 'required', 'string', 'max:256'],
            'password' => $this->newPasswordRules(),
            'password_confirmation' => ['required', 'string'],
            ...$this->serverControlledRules(),
        ];
    }
}
