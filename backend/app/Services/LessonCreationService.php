<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseTopic;
use App\Models\CourseUnit;
use App\Models\Lesson;
use App\Models\LessonImage;
use App\Models\User;
use App\Support\LessonBlocks;
use App\Support\VideoLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class LessonCreationService
{
    public function create(User $actor, Course $course, CourseTopic $topic, CourseUnit $unit, array $attributes): Lesson
    {
        $paths = [];
        try {
            return DB::transaction(function () use ($actor, $course, $topic, $unit, $attributes, &$paths): Lesson {
                // Serialize with outline removal, teaching-team edits and course deletion.
                $editor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $current = Course::lockForUpdate()->findOrFail($course->id);
                $parent = $current->topics()->findOrFail($topic->id);
                $section = $parent->units()->findOrFail($unit->id);
                Gate::forUser($editor)->authorize('update', $current);

                $video = VideoLink::parse($attributes['video_url'] ?? null);
                if (filled($attributes['video_url'] ?? null) && $video === null) {
                    throw ValidationException::withMessages(['video_url' => ['Introduce un enlace HTTPS válido de YouTube o Vimeo.']]);
                }
                $images = $attributes['images'] ?? [];
                if (count($images) > Lesson::MAX_IMAGES) {
                    throw ValidationException::withMessages(['images' => ['La lección admite un máximo de tres imágenes.']]);
                }
                $blocks = array_key_exists('blocks', $attributes) ? LessonBlocks::normalize($attributes['blocks'], count($images)) : null;
                if ($blocks !== null && (filled($attributes['body'] ?? null) || filled($attributes['video_url'] ?? null) || array_key_exists('body_format', $attributes))) {
                    throw ValidationException::withMessages(['blocks' => ['No combines bloques con los campos de texto o vídeo anteriores.']]);
                }
                if ($blocks === null && blank($attributes['body'] ?? null) && $video === null && $images === []) {
                    throw ValidationException::withMessages(['content' => ['Añade texto, un enlace de vídeo o una imagen a la lección.']]);
                }

                $lesson = new Lesson;
                $lesson->title = $attributes['title'];
                $lesson->body = $attributes['body'] ?? null;
                $lesson->body_format = $attributes['body_format'] ?? 'plain';
                $lesson->content_blocks = $blocks;
                $lesson->video_url = $video['url'] ?? null;
                $lesson->position = $section->lessons()->count() + 1;
                $lesson->author_id = $editor->id;
                if (! $section->lessons()->save($lesson)) {
                    throw new RuntimeException('Unable to create the lesson.');
                }

                foreach (array_values($images) as $index => $input) {
                    $path = $input['file']->store('lessons/images', 'local');
                    if (! is_string($path) || $path === '') {
                        throw new RuntimeException('Unable to store a lesson image.');
                    }
                    $paths[] = $path;
                    $image = new LessonImage;
                    $image->path = $path;
                    $image->alt = $input['alt'];
                    $image->position = $index + 1;
                    if (! $lesson->images()->save($image)) {
                        throw new RuntimeException('Unable to save a lesson image.');
                    }
                }

                return $lesson->load(['author:id,name', 'images', 'unit.topic.course.additionalCoaches:id']);
            });
        } catch (Throwable $exception) {
            // Uploaded bytes do not participate in the database rollback.
            foreach ($paths as $path) {
                try {
                    if (! Storage::disk('local')->delete($path)) {
                        report(new RuntimeException('Unable to clean up a failed lesson image upload.'));
                    }
                } catch (Throwable $cleanupError) {
                    report($cleanupError);
                }
            }
            throw $exception;
        }
    }
}
