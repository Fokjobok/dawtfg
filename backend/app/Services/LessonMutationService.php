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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class LessonMutationService
{
    public function update(User $actor, Course $course, CourseTopic $topic, CourseUnit $unit, Lesson $lesson, array $attributes): Lesson
    {
        $newPaths = [];
        try {
            [$updated, $removedPaths] = DB::transaction(function () use ($actor, $course, $topic, $unit, $lesson, $attributes, &$newPaths): array {
                [$editor, $current, $item] = $this->lock($actor, $course, $topic, $unit, $lesson);
                Gate::forUser($editor)->authorize('update', [$item, $current]);
                $oldImages = $item->images()->get();
                $removedPaths = [];
                if (array_key_exists('title', $attributes)) {
                    $item->title = $attributes['title'];
                }

                if (array_key_exists('blocks', $attributes)) {
                    if (filled($attributes['body'] ?? null) || filled($attributes['video_url'] ?? null) || array_key_exists('body_format', $attributes)) {
                        throw ValidationException::withMessages(['blocks' => ['No combines bloques con campos de texto o vídeo superiores.']]);
                    }
                    $uploads = $attributes['images'] ?? [];
                    [$blocks, $retainedIds, $alts] = $this->prepareBlocks($attributes['blocks'], $oldImages, count($uploads));
                    $item->content_blocks = $blocks;
                    $item->body = null;
                    $item->body_format = 'plain';
                    $item->video_url = null;
                    foreach ($oldImages as $image) {
                        if (! in_array($image->id, $retainedIds, true)) {
                            $removedPaths[] = $image->path;
                            if (! $image->delete()) {
                                throw new RuntimeException('Unable to remove a lesson image.');
                            }
                        } elseif (isset($alts[$image->id]) && $image->alt !== $alts[$image->id]) {
                            $image->alt = $alts[$image->id];
                            if (! $image->save()) {
                                throw new RuntimeException('Unable to update a lesson image description.');
                            }
                        }
                    }
                    $position = (int) ($oldImages->max('position') ?? 0);
                    foreach ($uploads as $input) {
                        $path = $input['file']->store('lessons/images', 'local');
                        if (! is_string($path) || $path === '') {
                            throw new RuntimeException('Unable to store a lesson image.');
                        }
                        $newPaths[] = $path;
                        $image = new LessonImage;
                        $image->path = $path;
                        $image->alt = $input['alt'];
                        $image->position = ++$position;
                        if (! $item->images()->save($image)) {
                            throw new RuntimeException('Unable to save a lesson image.');
                        }
                    }
                } elseif (array_intersect(['body', 'body_format', 'video_url', 'images'], array_keys($attributes))) {
                    abort_if($item->content_blocks !== null, 409, 'El contenido de esta lección debe editarse mediante bloques.');
                    if (isset($attributes['images'])) {
                        throw ValidationException::withMessages(['images' => ['Para modificar imágenes envía bloques.']]);
                    }
                    foreach (['body', 'body_format'] as $field) {
                        if (array_key_exists($field, $attributes)) {
                            $item->{$field} = $attributes[$field];
                        }
                    }
                    if (array_key_exists('video_url', $attributes)) {
                        $video = VideoLink::parse($attributes['video_url']);
                        if (filled($attributes['video_url']) && $video === null) {
                            throw ValidationException::withMessages(['video_url' => ['Introduce un enlace HTTPS válido de YouTube o Vimeo.']]);
                        }
                        $item->video_url = $video['url'] ?? null;
                    }
                    if (blank($item->body) && blank($item->video_url) && $oldImages->isEmpty()) {
                        throw ValidationException::withMessages(['content' => ['La lección debe conservar texto, vídeo o una imagen.']]);
                    }
                }
                $mediaChanged = $newPaths !== [] || $removedPaths !== [] || (isset($alts) && $oldImages->contains(fn ($image) => $image->wasChanged('alt')));
                if ($mediaChanged) {
                    $item->updated_at = $item->freshTimestamp();
                }
                if (($item->isDirty() || $mediaChanged) && ! $item->save()) {
                    throw new RuntimeException('Unable to update the lesson.');
                }

                return [$item->load(['author:id,name', 'images', 'unit.topic.course.additionalCoaches:id']), $removedPaths];
            });
        } catch (Throwable $exception) {
            $this->clean($newPaths);
            throw $exception;
        }
        $this->clean($removedPaths);

        return $updated;
    }

    public function delete(User $actor, Course $course, CourseTopic $topic, CourseUnit $unit, Lesson $lesson): void
    {
        $paths = DB::transaction(function () use ($actor, $course, $topic, $unit, $lesson): array {
            [$editor, $current, $item] = $this->lock($actor, $course, $topic, $unit, $lesson);
            Gate::forUser($editor)->authorize('delete', [$item, $current]);
            $paths = $item->images()->pluck('path')->all();
            if (! $item->delete()) {
                throw new RuntimeException('Unable to delete the lesson.');
            }
            foreach ($item->unit->lessons()->orderBy('position')->orderBy('id')->get() as $index => $sibling) {
                $sibling->position = $index + 1;
                if ($sibling->isDirty() && ! $sibling->save()) {
                    throw new RuntimeException('Unable to update lesson order.');
                }
            }

            return $paths;
        });
        $this->clean($paths);
    }

    private function lock(User $actor, Course $course, CourseTopic $topic, CourseUnit $unit, Lesson $lesson): array
    {
        // Same actor -> course order as outline, creation, membership edits and deletion.
        $editor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $current = Course::whereKey($course->id)->lockForUpdate()->firstOrFail();
        $parent = $current->topics()->findOrFail($topic->id);
        $section = $parent->units()->findOrFail($unit->id);
        $item = $section->lessons()->findOrFail($lesson->id);
        $item->setRelation('unit', $section);

        return [$editor, $current, $item];
    }

    private function prepareBlocks(array $blocks, Collection $images, int $uploadCount): array
    {
        Validator::make(['blocks' => $blocks], [
            'blocks' => ['required', 'array', 'list', 'min:1', 'max:'.LessonBlocks::MAX_BLOCKS],
            'blocks.*' => ['required', 'array:type,body,body_format,video_url,image_id,image_index,alt'],
        ])->validate();
        $referencedIds = [];
        $alts = [];
        foreach ($blocks as $index => $block) {
            if (($block['type'] ?? null) !== 'image') {
                continue;
            }
            $hasId = array_key_exists('image_id', $block);
            $hasIndex = array_key_exists('image_index', $block);
            if ($hasId === $hasIndex) {
                throw ValidationException::withMessages(['blocks.'.$index => ['Elige una imagen existente o una subida nueva.']]);
            }
            $prefix = 'blocks.'.$index.'.';
            Validator::make(['blocks' => [$index => $block]], $hasId ? [
                $prefix.'image_id' => ['required', 'integer', Rule::in($images->pluck('id')->all())],
                $prefix.'alt' => ['sometimes', 'required', 'string', 'max:180'],
            ] : [
                $prefix.'image_index' => ['required', 'integer', Rule::in($uploadCount > 0 ? range(0, $uploadCount - 1) : [])],
                $prefix.'alt' => ['prohibited'],
            ])->validate();
            if ($hasId) {
                $id = (int) $block['image_id'];
                $referencedIds[] = $id;
                if (isset($block['alt'])) {
                    if (isset($alts[$id]) && $alts[$id] !== $block['alt']) {
                        throw ValidationException::withMessages(['blocks.'.$index.'.alt' => ['Una imagen repetida debe usar la misma descripción.']]);
                    }
                    $alts[$id] = $block['alt'];
                }
            }
        }
        $retainedIds = $images->pluck('id')->filter(fn ($id) => in_array($id, $referencedIds, true))->values()->all();
        $total = count($retainedIds) + $uploadCount;
        if ($total > Lesson::MAX_IMAGES) {
            throw ValidationException::withMessages(['images' => ['La lección admite un máximo de tres imágenes, contando las conservadas.']]);
        }
        foreach ($blocks as &$block) {
            if (($block['type'] ?? null) === 'image') {
                $block['image_index'] = isset($block['image_id']) ? array_search((int) $block['image_id'], $retainedIds, true) : count($retainedIds) + (int) $block['image_index'];
                unset($block['image_id'], $block['alt']);
            }
        }
        unset($block);

        return [LessonBlocks::normalize($blocks, $total), $retainedIds, $alts];
    }

    private function clean(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                if (! Storage::disk('local')->delete($path)) {
                    report(new RuntimeException('Unable to clean up a lesson image.'));
                }
            } catch (Throwable $exception) {
                // Confirmed database changes remain successful; report orphaned bytes.
                report($exception);
            }
        }
    }
}
