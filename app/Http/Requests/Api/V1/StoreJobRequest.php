<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreJobRequest extends FormRequest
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
            'title' => ['required', 'string', 'max:180'],
            'description' => ['required', 'string', 'max:20000'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'work_mode' => ['required', 'string', 'in:online,onsite,hybrid'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'address' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'budget_min' => ['required', 'integer', 'min:1'],
            'budget_max' => ['required', 'integer', 'min:1', 'gte:budget_min'],
            'budget_type' => ['required', 'string', 'in:fixed,hourly'],
            'deadline_at' => ['nullable', 'date'],
            'spots_total' => ['nullable', 'integer', 'min:1', 'max:255'],
            'requirements' => ['nullable', 'array', 'max:30'],
            'requirements.*' => ['string', 'max:255'],
            'publish' => ['nullable', 'boolean'],
        ];
    }
}
