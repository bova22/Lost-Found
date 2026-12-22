<?php

namespace App\Http\Requests\Interactions;

use Illuminate\Foundation\Http\FormRequest;

class StoreResponseRequest extends FormRequest
{
    public function authorize(): bool { return $this->user() !== null; }

    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:1000'],
            'item_id' => ['prohibited'], 'responder_id' => ['prohibited'],
            'user_id' => ['prohibited'], 'status' => ['prohibited'],
        ];
    }
}
