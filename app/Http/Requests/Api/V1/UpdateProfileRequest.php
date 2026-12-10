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

            'profile' => ['sometimes', 'array'],
            'profile.headline' => ['sometimes', 'nullable', 'string', 'max:150'],
            'profile.bio' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'profile.date_of_birth' => ['sometimes', 'nullable', 'date', 'before:today'],
            'profile.city_id' => ['sometimes', 'nullable', 'integer', 'exists:cities,id'],
            'profile.skills' => ['sometimes', 'nullable', 'array', 'max:30'],
            'profile.skills.*' => ['string', 'max:50'],
            'profile.company_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'profile.company_description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'profile.company_website' => ['sometimes', 'nullable', 'url', 'max:255'],
            'profile.company_logo_path' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
