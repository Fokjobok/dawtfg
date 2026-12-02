<?php

namespace App\Http\Resources;

use App\Support\VideoLink;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LessonResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'body_format' => $this->body_format,
            'images' => $this->images->map(fn ($image) => [
                'id' => $image->id,
                'alt' => $image->alt,
                'url' => route('api.v1.lessons.images.show', [
                    'course' => $this->unit->topic->course_id,
                    'topic' => $this->unit->course_topic_id,
                    'unit' => $this->course_unit_id,
                    'lesson' => $this->id,
                    'image' => $image->id,
                ], absolute: false),
            ])->all(),
            'position' => $this->position,
            'author' => $this->author ? ['id' => $this->author->id, 'name' => $this->author->name] : null,
            'video' => VideoLink::parse($this->video_url),
        ];
    }
}
