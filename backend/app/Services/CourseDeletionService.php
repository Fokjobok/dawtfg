<?php

namespace App\Services;

use App\Models\Course;
use App\Models\LessonImage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class CourseDeletionService
{
    public function delete(User $actor, Course $course): void
    {
        $paths = DB::transaction(function () use ($actor, $course): array {
            $snapshot = Course::findOrFail($course->id);
            // Keep the user-before-course lock order shared with course updates.
            $users = User::whereKey(array_filter([$actor->id, $snapshot->coach_id]))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $current = Course::lockForUpdate()->findOrFail($course->id);
            $editor = $users->get($actor->id);
            abort_unless($editor, 403);
            Gate::forUser($editor)->authorize('delete', $current);

            $paths = ['cover' => $current->cover_path, 'banner' => $current->banner_path];
            // Read file paths before cascading lesson/image rows disappear.
            $lessonPaths = LessonImage::whereHas('lesson.unit.topic', fn ($query) => $query->where('course_id', $current->id))
                ->pluck('path', 'id');
            foreach ($lessonPaths as $id => $path) {
                $paths['lesson_image_'.$id] = $path;
            }
            if (! $current->delete()) {
                throw new RuntimeException('Unable to delete the course.');
            }

            return $paths;
        });

        // A failed database deletion must never remove the original image.
        foreach ($paths as $kind => $path) {
            if (is_string($path) && $path !== '') {
                try {
                    if (! Storage::disk('local')->delete($path)) {
                        report(new RuntimeException("Unable to clean up a deleted course {$kind}."));
                    }
                } catch (Throwable $exception) {
                    // The database deletion is already confirmed; report the orphan for cleanup.
                    report($exception);
                }
            }
        }
    }
}
