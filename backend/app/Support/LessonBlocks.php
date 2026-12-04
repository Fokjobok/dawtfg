<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LessonBlocks
{
    public const MAX_BLOCKS = 30;

    public static function normalize(array $blocks, int $imageCount): array
    {
        Validator::make(['blocks' => $blocks], [
            'blocks' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_BLOCKS],
        ])->validate();
        $rules = [
            'blocks' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_BLOCKS],
            'blocks.*' => ['required', 'array:type,body,body_format,video_url,image_index'],
            'blocks.*.type' => ['required', Rule::in(['text', 'image', 'video'])],
        ];
        foreach ($blocks as $index => $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            $prefix = 'blocks.'.$index.'.';
            $rules[$prefix.'body'] = $type === 'text' ? ['required', 'string', 'max:30000'] : ['prohibited'];
            $rules[$prefix.'body_format'] = $type === 'text' ? ['sometimes', 'required', Rule::in(['plain', 'markdown'])] : ['prohibited'];
            $rules[$prefix.'image_index'] = $type === 'image'
                ? ['required', 'integer', Rule::in($imageCount > 0 ? range(0, $imageCount - 1) : [])] : ['prohibited'];
            $rules[$prefix.'video_url'] = $type === 'video' ? ['bail', 'required', 'string', 'max:2048',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (VideoLink::parse($value) === null) {
                        $fail('Introduce un enlace HTTPS válido de YouTube o Vimeo.');
                    }
                }] : ['prohibited'];
        }
        Validator::make(['blocks' => $blocks], $rules)->validate();

        $normalized = [];
        $textLength = 0;
        $usedImages = [];
        foreach ($blocks as $block) {
            if ($block['type'] === 'text') {
                $textLength += mb_strlen($block['body']);
                $normalized[] = ['type' => 'text', 'body' => $block['body'], 'body_format' => $block['body_format'] ?? 'markdown'];
            } elseif ($block['type'] === 'video') {
                $normalized[] = ['type' => 'video', 'video_url' => VideoLink::parse($block['video_url'])['url']];
            } else {
                $imageIndex = (int) $block['image_index'];
                $usedImages[$imageIndex] = true;
                $normalized[] = ['type' => 'image', 'image_index' => $imageIndex];
            }
        }
        if ($textLength > 30000) {
            throw ValidationException::withMessages(['blocks' => ['El texto total de la lección no puede superar 30000 caracteres.']]);
        }
        if (count($usedImages) !== $imageCount) {
            throw ValidationException::withMessages(['images' => ['Todas las imágenes subidas deben aparecer en un bloque de la lección.']]);
        }

        return $normalized;
    }
}
