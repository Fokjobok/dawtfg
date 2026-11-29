<?php

namespace App\Http\Requests;

use App\Enums\CourseLevel;
use App\Enums\UserRole;
use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Course::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'specialty_id' => ['required', 'integer', 'exists:specialties,id'],
            'price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'additional_coach_ids' => ['sometimes', 'array', 'max:'.Course::MAX_ADDITIONAL_COACHES],
            'additional_coach_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'coach_id' => [Rule::requiredIf($this->user()?->role === UserRole::Administrator), 'integer', 'exists:users,id'],
            'cover' => ['sometimes', 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=4096,max_height=2048'],
            'banner' => ['sometimes', 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048',
                Rule::dimensions()->maxWidth(4096)->maxHeight(2048)
                    ->minRatio((21 / 9) * 0.995)->maxRatio((21 / 9) * 1.005)],
            'banner_path' => ['prohibited'],
            'status' => ['sometimes', 'required', Rule::in(['draft', 'published'])],
            'level' => ['sometimes', 'required', Rule::enum(CourseLevel::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'banner.dimensions' => 'El banner debe aproximarse a la proporción 21:9 (tolerancia del 0,5 %) y no superar 4096 × 2048 píxeles.',
            'additional_coach_ids.max' => 'El curso admite un responsable y un máximo de tres Coaches colaboradores.',
        ];
    }
}
