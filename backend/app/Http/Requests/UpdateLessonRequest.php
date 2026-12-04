<?php

namespace App\Http\Requests;

use Illuminate\Validation\Validator;

class UpdateLessonRequest extends StoreLessonRequest
{
    public function authorize(): bool
    {
        return $this->user('web')?->can('update', [$this->route('lesson'), $this->route('course')]) ?? false;
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['title'] = ['sometimes', 'required', 'string', 'max:150'];

        return $rules;
    }

    public function after(): array
    {
        // Content is validated against the current locked lesson by the mutation service.
        return [function (Validator $validator): void {
            if (! $validator->errors()->any() && ! $this->hasAny(['title', 'body', 'body_format', 'video_url', 'blocks'])) {
                $validator->errors()->add('content', 'Envía al menos un campo de la lección.');
            }
            if ($this->has('images') && ! $this->has('blocks')) {
                $validator->errors()->add('images', 'Para modificar imágenes envía el contenido mediante bloques.');
            }
        }];
    }
}
