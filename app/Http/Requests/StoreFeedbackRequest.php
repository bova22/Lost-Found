<?php

namespace App\Http\Requests;

use App\Models\FeedbackMessage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFeedbackRequest extends FormRequest
{
    protected $redirectRoute = 'feedback';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'topic' => ['required', 'string', Rule::in(array_keys(FeedbackMessage::TOPICS))],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'Заполните это поле.',
            'string' => 'Введите текст.',
            'email.email' => 'Укажите действующий адрес электронной почты.',
            'topic.in' => 'Выберите тему из списка.',
            'message.min' => 'Опишите вопрос подробнее, минимум 10 символов.',
            'max' => 'Допустимо не более :max символов.',
        ];
    }
}
