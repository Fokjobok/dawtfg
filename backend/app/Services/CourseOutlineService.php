<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseTopic;
use App\Models\CourseUnit;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CourseOutlineService
{
    public function createTopic(User $actor, Course $course, array $attributes): CourseTopic
    {
        return $this->withinCourse($actor, $course, fn ($current) => $this->insert($current->topics(), new CourseTopic, $attributes));
    }

    public function updateTopic(User $actor, Course $course, CourseTopic $topic, array $attributes): CourseTopic
    {
        return $this->withinCourse($actor, $course, function ($current) use ($topic, $attributes) {
            $node = $current->topics()->findOrFail($topic->id);

            return $this->update($current->topics(), $node, $attributes);
        });
    }

    public function deleteTopic(User $actor, Course $course, CourseTopic $topic): void
    {
        $this->withinCourse($actor, $course, function ($current) use ($topic): void {
            $node = $current->topics()->findOrFail($topic->id);
            abort_if($node->units()->exists(), 409, 'Solo se pueden borrar unidades vacías, sin apartados.');
            $this->remove($current->topics(), $node);
        }, deleting: true);
    }

    public function createUnit(User $actor, Course $course, CourseTopic $topic, array $attributes): CourseUnit
    {
        return $this->withinCourse($actor, $course, function ($current) use ($topic, $attributes) {
            $parent = $current->topics()->findOrFail($topic->id);

            return $this->insert($parent->units(), new CourseUnit, $attributes);
        });
    }

    public function updateUnit(User $actor, Course $course, CourseTopic $topic, CourseUnit $unit, array $attributes): CourseUnit
    {
        return $this->withinCourse($actor, $course, function ($current) use ($topic, $unit, $attributes) {
            $parent = $current->topics()->findOrFail($topic->id);

            return $this->update($parent->units(), $parent->units()->findOrFail($unit->id), $attributes);
        });
    }

    public function deleteUnit(User $actor, Course $course, CourseTopic $topic, CourseUnit $unit): void
    {
        $this->withinCourse($actor, $course, function ($current) use ($topic, $unit): void {
            $parent = $current->topics()->findOrFail($topic->id);
            $node = $parent->units()->findOrFail($unit->id);
            abort_if($node->lessons()->exists(), 409, 'Solo se pueden borrar apartados vacíos, sin lecciones.');
            $this->remove($parent->units(), $node);
        }, deleting: true);
    }

    private function withinCourse(User $actor, Course $course, Closure $operation, bool $deleting = false): mixed
    {
        return DB::transaction(function () use ($actor, $course, $operation, $deleting) {
            // Serialize outline changes with team edits, enrollment changes and course deletion.
            $editor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $current = Course::whereKey($course->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($editor)->authorize($deleting ? 'delete' : 'update', $current);

            return $operation($current);
        });
    }

    private function insert(HasMany $siblings, Model $node, array $attributes): Model
    {
        $last = $siblings->count() + 1;
        $position = $attributes['position'] ?? $last;
        $this->validatePosition($position, $last);
        $node->title = $attributes['title'];
        $node->position = $last;
        if (! $siblings->save($node)) {
            throw new RuntimeException('Unable to create an outline item.');
        }
        $this->place($siblings, $node, $position);

        return $node->refresh();
    }

    private function update(HasMany $siblings, Model $node, array $attributes): Model
    {
        if (array_key_exists('title', $attributes)) {
            $node->title = $attributes['title'];
        }
        $this->place($siblings, $node, $attributes['position'] ?? $node->position);

        return $node->refresh();
    }

    private function place(HasMany $siblings, Model $node, int $position): void
    {
        $ordered = $siblings->orderBy('position')->orderBy('id')->get()->reject(fn ($item) => $item->id === $node->id)->values();
        $this->validatePosition($position, $ordered->count() + 1);
        $ordered->splice($position - 1, 0, [$node]);
        foreach ($ordered as $index => $item) {
            $item->position = $index + 1;
            if ($item->isDirty() && ! $item->save()) {
                throw new RuntimeException('Unable to update an outline item.');
            }
        }
    }

    private function remove(HasMany $siblings, Model $node): void
    {
        if (! $node->delete()) {
            throw new RuntimeException('Unable to delete an outline item.');
        }
        foreach ($siblings->orderBy('position')->orderBy('id')->get() as $index => $item) {
            $item->position = $index + 1;
            if ($item->isDirty() && ! $item->save()) {
                throw new RuntimeException('Unable to reorder outline items.');
            }
        }
    }

    private function validatePosition(int $position, int $maximum): void
    {
        if ($position < 1 || $position > $maximum) {
            throw ValidationException::withMessages(['position' => ['La posición está fuera del temario actual.']]);
        }
    }
}
