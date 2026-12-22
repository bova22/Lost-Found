<?php

namespace App\Http\Requests\Interactions;

use App\Enums\ReportReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReportRequest extends FormRequest
{
    public function authorize(): bool { return $this->user() !== null; }
    public function rules(): array
    {
        return [
            'reason' => ['required', Rule::enum(ReportReason::class)],
            'comment' => ['nullable', 'string', 'max:1000'],
            'item_id' => ['prohibited'], 'reporter_id' => ['prohibited'],
            'moderator_id' => ['prohibited'], 'moderator_note' => ['prohibited'],
            'status' => ['prohibited'], 'resolved_at' => ['prohibited'],
        ];
    }
}
