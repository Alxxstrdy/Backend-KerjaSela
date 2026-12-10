<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class UpdateJobRequest extends FormRequest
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
        return [
            'title' => ['sometimes', 'string', 'max:180'],
            'description' => ['sometimes', 'string', 'max:20000'],
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'work_mode' => ['sometimes', 'string', 'in:online,onsite,hybrid'],
            'city_id' => ['sometimes', 'nullable', 'integer', 'exists:cities,id'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'budget_min' => ['sometimes', 'integer', 'min:1'],
            'budget_max' => ['sometimes', 'integer', 'min:1', 'gte:budget_min'],
            'budget_type' => ['sometimes', 'string', 'in:fixed,hourly'],
            'deadline_at' => ['sometimes', 'nullable', 'date'],
            'spots_total' => ['sometimes', 'integer', 'min:1', 'max:255'],
            'requirements' => ['sometimes', 'nullable', 'array', 'max:30'],
            'requirements.*' => ['string', 'max:255'],
        ];
    }
}
