<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateCourseOutlineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('web')?->can('update', $this->route('course')) ?? false;
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:150'],
            'position' => ['sometimes', 'required', 'integer', 'min:1'],
            'course_id' => ['prohibited'],
            'course_topic_id' => ['prohibited'],
            'id' => ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->hasAny(['title', 'position'])) {
                $validator->errors()->add('outline', 'Indica un nombre o una posición.');
            }
        }];
    }
}
