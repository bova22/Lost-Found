<?php

namespace App\Http\Requests\Interactions;

use App\Enums\ResponseStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateResponseRequest extends FormRequest
{
    public function authorize(): bool { return $this->user() !== null; }
    public function rules(): array
    {
        return ['status' => ['required', Rule::enum(ResponseStatus::class)], 'item_id' => ['prohibited'], 'responder_id' => ['prohibited'], 'message' => ['prohibited']];
    }
}
