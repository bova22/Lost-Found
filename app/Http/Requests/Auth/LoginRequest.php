<?php

namespace App\Http\Requests\Auth;

class LoginRequest extends AuthRequest
{
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'email:rfc', 'max:254'],
            'password' => $this->credentialPasswordRules(),
            'remember' => ['prohibited'],
            ...$this->serverControlledRules(),
        ];
    }
}
