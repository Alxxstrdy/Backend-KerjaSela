<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class AnswerJobQuestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'answer' => ['required', 'string', 'min:2', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'answer.required' => 'Tulis jawaban untuk pertanyaan ini.',
            'answer.min' => 'Jawaban terlalu pendek, minimal 2 karakter.',
            'answer.max' => 'Jawaban maksimal 2000 karakter.',
        ];
    }
}
