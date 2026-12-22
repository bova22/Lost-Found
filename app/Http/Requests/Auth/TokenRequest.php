<?php

namespace App\Http\Requests\Auth;

class TokenRequest extends LoginRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'device_name' => ['bail', 'sometimes', 'required', 'string', 'max:100'],
            'abilities' => ['prohibited'],
            'expires_at' => ['prohibited'],
            'expires_in' => ['prohibited'],
            'token' => ['prohibited'],
        ];
    }
}
