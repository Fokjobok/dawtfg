<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;

class LessonPolicy
{
    public function update(User $actor, Lesson $lesson, Course $course): bool
    {
        if ($actor->role === UserRole::Administrator) {
            return true;
        }
        if ($actor->role !== UserRole::Coach) {
            return false;
        }
        if ((int) $course->coach_id === $actor->id) {
            return true;
        }

        return (int) $lesson->author_id === $actor->id && ($course->relationLoaded('additionalCoaches')
            ? $course->additionalCoaches->contains('id', $actor->id)
            : $course->additionalCoaches()->whereKey($actor->id)->exists());
    }

    public function delete(User $actor, Lesson $lesson, Course $course): bool
    {
        return $this->update($actor, $lesson, $course);
    }
}
