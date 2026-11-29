<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCourseOutlineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('web')?->can('update', $this->route('course')) ?? false;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:150'],
            'position' => ['sometimes', 'required', 'integer', 'min:1'],
            'course_id' => ['prohibited'],
            'course_topic_id' => ['prohibited'],
            'id' => ['prohibited'],
        ];
    }
}
