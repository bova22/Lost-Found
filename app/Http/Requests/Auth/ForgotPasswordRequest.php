<?php

namespace App\Http\Requests\Auth;

class ForgotPasswordRequest extends AuthRequest
{
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'email:rfc', 'max:254'],
        ];
    }
}
