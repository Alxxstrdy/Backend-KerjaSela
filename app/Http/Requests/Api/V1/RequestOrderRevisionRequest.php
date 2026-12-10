<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class RequestOrderRevisionRequest extends FormRequest
{
    /**
     * Otorisasi sisi order dilakukan oleh OrderPolicy di controller.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Rapikan catatan sebelum validasi supaya spasi kosong tidak dianggap isi.
     */
    protected function prepareForValidation(): void
    {
        $note = $this->input('note');

        if (is_string($note)) {
            $this->merge(['note' => trim($note)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'note.required' => 'Catatan revisi wajib diisi.',
            'note.string' => 'Catatan revisi harus berupa teks.',
            'note.min' => 'Catatan revisi minimal 5 karakter.',
            'note.max' => 'Catatan revisi maksimal 1.000 karakter.',
        ];
    }
}
