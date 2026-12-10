<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreJobQuestionRequest extends FormRequest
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
            'question' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'question.required' => 'Tulis pertanyaanmu dulu.',
            'question.min' => 'Pertanyaan terlalu pendek, minimal 5 karakter.',
            'question.max' => 'Pertanyaan maksimal 1000 karakter.',
        ];
    }
}
