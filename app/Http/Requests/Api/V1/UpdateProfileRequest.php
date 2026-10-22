<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $userId = $this->user()?->id;

        return [
            'name' => ['sometimes', 'string', 'max:120'],
            'username' => [
                'sometimes',
                'string',
                'min:3',
                'max:60',
                'regex:/^[a-z0-9._-]+$/i',
                Rule::unique('users', 'username')->ignore($userId),
            ],
            'email' => [
                'sometimes',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($userId),
            ],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],

            'worker' => ['sometimes', 'array'],
            'worker.headline' => ['nullable', 'string', 'max:150'],
            'worker.bio' => ['nullable', 'string', 'max:5000'],
            'worker.city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'worker.skills' => ['nullable', 'array', 'max:30'],
            'worker.skills.*' => ['string', 'max:60'],

            'employer' => ['sometimes', 'array'],
            'employer.company_name' => ['nullable', 'string', 'max:150'],
            'employer.description' => ['nullable', 'string', 'max:5000'],
            'employer.website' => ['nullable', 'url', 'max:255'],
            'employer.city_id' => ['nullable', 'integer', 'exists:cities,id'],
        ];
    }
}
