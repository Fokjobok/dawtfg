<?php

namespace App\Http\Resources;

use App\Support\VideoLink;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LessonResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $images = $this->images->map(fn ($image) => [
            'id' => $image->id,
            'alt' => $image->alt,
            'url' => route('api.v1.lessons.images.show', [
                'course' => $this->unit->topic->course_id,
                'topic' => $this->unit->course_topic_id,
                'unit' => $this->course_unit_id,
                'lesson' => $this->id,
                'image' => $image->id,
            ], absolute: false),
        ])->all();
        $blocks = [];
        if ($this->content_blocks === null) {
            // Adapt previous lessons at read time without modifying their stored data.
            if (filled($this->body)) {
                $blocks[] = ['type' => 'text', 'body' => $this->body, 'body_format' => $this->body_format];
            }
            foreach ($images as $image) {
                $blocks[] = ['type' => 'image', 'image' => $image];
            }
            if ($video = VideoLink::parse($this->video_url)) {
                $blocks[] = ['type' => 'video', 'video' => $video];
            }
        } else {
            foreach ($this->content_blocks as $block) {
                $blocks[] = match ($block['type']) {
                    'text' => $block,
                    'image' => ['type' => 'image', 'image' => $images[$block['image_index']] ?? null],
                    'video' => ['type' => 'video', 'video' => VideoLink::parse($block['video_url'])],
                };
            }
        }

        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'body_format' => $this->body_format,
            'images' => $images,
            'blocks' => $blocks,
            'content_mode' => $this->content_blocks === null ? 'legacy' : 'blocks',
            'can_edit' => $request->user('web')?->can('update', [$this->resource, $this->unit->topic->course]) ?? false,
            'can_delete' => $request->user('web')?->can('delete', [$this->resource, $this->unit->topic->course]) ?? false,
            'position' => $this->position,
            'author' => $this->author ? ['id' => $this->author->id, 'name' => $this->author->name] : null,
            'video' => VideoLink::parse($this->video_url),
        ];
    }
}
