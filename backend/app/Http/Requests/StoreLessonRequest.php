<?php

namespace App\Http\Requests;

use App\Models\Lesson;
use App\Support\VideoLink;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreLessonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('web')?->can('update', $this->route('course')) ?? false;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:150'],
            'body' => ['nullable', 'string', 'max:30000'],
            'body_format' => ['sometimes', 'required', Rule::in(['plain', 'markdown'])],
            'images' => ['sometimes', 'array', 'list', 'min:1', 'max:'.Lesson::MAX_IMAGES],
            'images.*' => ['required', 'array:file,alt'],
            'images.*.file' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=4096,max_height=2048'],
            'images.*.alt' => ['required', 'string', 'max:180'],
            'video_url' => ['bail', 'nullable', 'string', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                if (VideoLink::parse($value) === null) {
                    $fail('Introduce un enlace HTTPS válido de YouTube o Vimeo.');
                }
            }],
            'author_id' => ['prohibited'],
            'course_id' => ['prohibited'],
            'course_topic_id' => ['prohibited'],
            'course_unit_id' => ['prohibited'],
            'id' => ['prohibited'],
            'position' => ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $validator->errors()->any() && blank($this->input('body')) && blank($this->input('video_url')) && count($this->file('images', [])) === 0) {
                $validator->errors()->add('content', 'Añade texto, un enlace de vídeo o una imagen a la lección.');
            }
        }];
    }
}
