<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListCourseOutlineRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless($this->user('web')?->can('viewClassroom', $this->route('course')), 404);

        return true;
    }

    public function rules(): array
    {
        return ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];
    }
}
