<?php

namespace App\Http\Requests\Interactions;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ModerationDecisionRequest extends FormRequest
{
    public function authorize(): bool { return $this->user()?->isModerator() ?? false; }
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['resolved', 'dismissed'])],
            'moderator_note' => ['required', 'string', 'max:1000'],
            'hide_item' => ['sometimes', 'boolean'],
            'moderator_id' => ['prohibited'], 'reporter_id' => ['prohibited'],
            'resolved_at' => ['prohibited'], 'details_json' => ['prohibited'],
        ];
    }
    public function after(): array
    {
        return [function ($validator) {
            if ($this->input('status') === 'dismissed' && $this->boolean('hide_item')) {
                $validator->errors()->add('hide_item', 'Отклонённая жалоба не может скрывать объявление.');
            }
        }];
    }
}
