<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseUnit;
use App\Models\Specialty;
use App\Models\User;
use App\Services\CourseOutlineService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class CourseOutlineTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role = UserRole::Coach): User
    {
        $user = new User(['name' => 'Outline '.User::count(), 'email' => 'outline'.User::count().'@example.test', 'password' => 'Test-only-password-123']);
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function fixture(string $status = 'published'): array
    {
        $owner = $this->user();
        $collaborator = $this->user();
        $admin = $this->user(UserRole::Administrator);
        $student = $this->user(UserRole::Student);
        $specialty = Specialty::create(['name' => 'Outline '.Specialty::count()]);
        foreach ([$owner, $collaborator] as $coach) {
            $coach->specialties()->attach($specialty);
        }
        $course = new Course;
        $course->forceFill(['title' => 'Course outline', 'description' => 'Description', 'coach_id' => $owner->id, 'specialty_id' => $specialty->id, 'status' => $status, 'price' => 0])->save();
        $course->additionalCoaches()->attach($collaborator);
        $course->enrollments()->create(['user_id' => $student->id]);
        $outline = app(CourseOutlineService::class);
        $topic = $outline->createTopic($owner, $course, ['title' => 'First topic']);
        $unit = $outline->createUnit($owner, $course, $topic, ['title' => 'First unit']);
        $base = '/api/v1/courses/'.$course->id;
        $topics = $base.'/topics';
        $units = $topics.'/'.$topic->id.'/units';

        return compact('owner', 'collaborator', 'admin', 'student', 'course', 'topic', 'unit', 'base', 'topics', 'units', 'outline');
    }

    public function test_guests_cannot_read_or_mutate_the_outline(): void
    {
        $f = $this->fixture();
        foreach ([$f['base'].'/classroom', $f['topics'], $f['units']] as $path) {
            $this->getJson($path)->assertUnauthorized();
            $this->head($path)->assertUnauthorized()->assertContent('');
        }
        $this->postJson($f['topics'], ['title' => 'Hidden'])->assertUnauthorized();
        $this->patchJson($f['topics'].'/'.$f['topic']->id, ['title' => 'Hidden'])->assertUnauthorized();
        $this->deleteJson($f['units'].'/'.$f['unit']->id)->assertUnauthorized();
    }

    public function test_unenrolled_students_and_unrelated_coaches_cannot_discover_the_classroom(): void
    {
        $f = $this->fixture();
        foreach ([$this->user(UserRole::Student), $this->user()] as $actor) {
            $this->actingAs($actor, 'web');
            foreach ([$f['base'].'/classroom', $f['topics'], $f['units']] as $path) {
                $this->getJson($path)->assertNotFound()->assertExactJson(['error' => 'Not Found', 'code' => 404]);
            }
        }
    }

    public function test_enrolled_student_reads_private_metadata_and_paginated_outline_but_cannot_manage_it(): void
    {
        $f = $this->fixture();
        $f['outline']->createTopic($f['owner'], $f['course'], ['title' => 'Second topic']);
        $f['outline']->createUnit($f['owner'], $f['course'], $f['topic'], ['title' => 'Second unit']);
        $this->actingAs($f['student'], 'web')->getJson($f['base'].'/classroom')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['data' => [
                'id' => $f['course']->id, 'title' => 'Course outline', 'status' => 'published', 'can_manage' => false, 'can_delete_outline' => false,
            ]]);
        $this->getJson($f['topics'].'?per_page=1&page=2')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.title', 'Second topic')->assertJsonPath('data.0.position', 2)->assertJsonPath('data.0.units_count', 0);
        $this->getJson($f['units'].'?per_page=1')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0', ['id' => $f['unit']->id, 'title' => 'First unit', 'position' => 1, 'lessons_count' => 0]);
        foreach ([$f['base'].'/classroom', $f['topics'], $f['units']] as $path) {
            $this->head($path)->assertOk()->assertContent('');
        }
        $this->postJson($f['topics'], ['title' => 'Denied'])->assertForbidden();
        $this->postJson($f['units'], ['title' => 'Denied'])->assertForbidden();
        $this->patchJson($f['topics'].'/'.$f['topic']->id, ['title' => 'Denied'])->assertForbidden();
        $this->patchJson($f['units'].'/'.$f['unit']->id, ['position' => 2])->assertForbidden();
        $this->deleteJson($f['units'].'/'.$f['unit']->id)->assertForbidden();
        $this->deleteJson($f['topics'].'/'.$f['topic']->id)->assertForbidden();
    }

    public function test_withdrawn_or_unpublished_course_access_is_revoked_for_the_enrolled_account(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['student'], 'web');
        $f['course']->enrollments()->delete();
        $this->getJson($f['base'].'/classroom')->assertNotFound();
        $f['course']->enrollments()->create(['user_id' => $f['student']->id]);
        $f['course']->forceFill(['status' => 'draft'])->save();
        $this->getJson($f['base'].'/classroom')->assertNotFound();
        $this->getJson($f['topics'])->assertNotFound();
        $f['course']->forceFill(['status' => 'published'])->save();
        $f['owner']->specialties()->detach();
        $this->getJson($f['units'])->assertNotFound();
    }

    public function test_existing_enrollment_still_allows_reading_after_a_role_change_without_teaching_permissions(): void
    {
        $f = $this->fixture();
        $f['student']->role = UserRole::Coach;
        $f['student']->save();
        $this->actingAs($f['student'], 'web')->getJson($f['base'].'/classroom')->assertOk()
            ->assertJsonPath('data.can_manage', false)->assertJsonPath('data.can_delete_outline', false);
        $this->getJson($f['topics'])->assertOk();
        $this->postJson($f['topics'], ['title' => 'Denied'])->assertForbidden();
    }

    #[DataProvider('editors')]
    public function test_teaching_staff_can_manage_draft_topics_and_units(string $actor): void
    {
        $f = $this->fixture('draft');
        $this->actingAs($f[$actor], 'web')->getJson($f['base'].'/classroom')->assertOk()
            ->assertJsonPath('data.can_manage', true)->assertJsonPath('data.can_delete_outline', $actor !== 'collaborator');
        $topic = $this->postJson($f['topics'], ['title' => '  New topic  ', 'position' => 1])->assertCreated()
            ->assertJsonPath('data.title', 'New topic')->assertJsonPath('data.position', 1)->assertJsonPath('data.units_count', 0)->json('data.id');
        $units = $f['topics'].'/'.$topic.'/units';
        $unit = $this->postJson($units, ['title' => 'New unit'])->assertCreated()->assertJsonPath('data.position', 1)->json('data.id');
        $this->patchJson($f['topics'].'/'.$topic, ['title' => 'Renamed topic', 'position' => 2])->assertOk()->assertJsonPath('data.position', 2);
        $this->patchJson($units.'/'.$unit, ['title' => 'Renamed unit'])->assertOk()->assertJsonPath('data.title', 'Renamed unit');
        $this->assertSame([1, 2], $f['course']->topics()->orderBy('position')->pluck('position')->all());
        if ($actor === 'collaborator') {
            $this->deleteJson($units.'/'.$unit)->assertForbidden();
            $empty = $this->postJson($f['topics'], ['title' => 'Empty topic'])->assertCreated()->json('data.id');
            $this->deleteJson($f['topics'].'/'.$empty)->assertForbidden();
        } else {
            $this->deleteJson($f['topics'].'/'.$topic)->assertConflict();
            $this->deleteJson($units.'/'.$unit)->assertNoContent();
            $this->deleteJson($f['topics'].'/'.$topic)->assertNoContent();
        }
    }

    public static function editors(): array
    {
        return [['owner'], ['collaborator'], ['admin']];
    }

    public function test_positions_shift_without_leaving_gaps_after_moves_and_deletions(): void
    {
        $f = $this->fixture();
        $second = $f['outline']->createUnit($f['owner'], $f['course'], $f['topic'], ['title' => 'Second']);
        $third = $f['outline']->createUnit($f['owner'], $f['course'], $f['topic'], ['title' => 'Third']);
        $this->actingAs($f['owner'], 'web')->patchJson($f['units'].'/'.$third->id, ['position' => 1])->assertOk();
        $this->getJson($f['units'])->assertOk()->assertJsonPath('data.0.id', $third->id)->assertJsonPath('data.1.id', $f['unit']->id);
        $this->deleteJson($f['units'].'/'.$f['unit']->id)->assertNoContent();
        $this->assertSame([$third->id, $second->id], $f['topic']->units()->orderBy('position')->pluck('id')->all());
        $this->assertSame([1, 2], $f['topic']->units()->orderBy('position')->pluck('position')->all());
    }

    public function test_parent_binding_rejects_cross_course_topics_and_cross_topic_units(): void
    {
        $a = $this->fixture();
        $b = $this->fixture();
        $this->actingAs($a['admin'], 'web');
        $wrongTopic = $a['topics'].'/'.$b['topic']->id;
        $this->getJson($wrongTopic.'/units')->assertNotFound();
        $this->postJson($wrongTopic.'/units', ['title' => 'Denied'])->assertNotFound();
        $this->patchJson($wrongTopic, ['title' => 'Denied'])->assertNotFound();
        $this->deleteJson($wrongTopic)->assertNotFound();
        $wrongUnit = $a['units'].'/'.$b['unit']->id;
        $this->patchJson($wrongUnit, ['title' => 'Denied'])->assertNotFound();
        $this->deleteJson($wrongUnit)->assertNotFound();
        $this->assertDatabaseHas('course_units', ['id' => $b['unit']->id, 'title' => 'First unit']);
    }

    public function test_invalid_titles_positions_parents_empty_updates_and_pagination_are_rejected(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner'], 'web');
        foreach ([['title' => ' '], ['title' => str_repeat('a', 151)], ['title' => []], ['title' => 'New', 'position' => 0], ['title' => 'New', 'position' => 99], ['title' => 'New', 'course_id' => 99]] as $body) {
            $this->postJson($f['topics'], $body)->assertUnprocessable();
            $this->postJson($f['units'], $body)->assertUnprocessable();
        }
        foreach ([[], ['title' => null], ['position' => 99], ['course_topic_id' => 99]] as $body) {
            $this->patchJson($f['topics'].'/'.$f['topic']->id, $body)->assertUnprocessable();
            $this->patchJson($f['units'].'/'.$f['unit']->id, $body)->assertUnprocessable();
        }
        $this->getJson($f['topics'].'?per_page=101&page=0')->assertUnprocessable();
        $this->getJson($f['units'].'?per_page=101&page=0')->assertUnprocessable();
        $this->assertDatabaseCount('course_topics', 1);
        $this->assertDatabaseCount('course_units', 1);
    }

    public function test_repeating_the_same_title_and_position_does_not_change_timestamps(): void
    {
        $f = $this->fixture();
        $before = $f['topic']->fresh()->updated_at->toISOString();
        $this->travel(1)->minutes();
        $this->actingAs($f['owner'], 'web')->patchJson($f['topics'].'/'.$f['topic']->id, ['title' => 'First topic', 'position' => 1])->assertOk();
        $this->assertSame($before, $f['topic']->fresh()->updated_at->toISOString());
    }

    public function test_mutations_require_real_csrf_without_origin(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner'], 'web');
        $this->app->instance('env', 'local');
        $this->postJson($f['topics'], ['title' => 'Denied'])->assertStatus(419);
        $this->patchJson($f['units'].'/'.$f['unit']->id, ['title' => 'Denied'])->assertStatus(419);
        $this->deleteJson($f['units'].'/'.$f['unit']->id)->assertStatus(419);
        $this->withSession(['_token' => 'outline-test-token'])->withHeader('X-CSRF-TOKEN', 'outline-test-token')
            ->postJson($f['topics'], ['title' => 'Allowed'])->assertCreated();
    }

    public function test_service_rechecks_role_and_relationship_even_with_stale_actor_or_parent_models(): void
    {
        $f = $this->fixture();
        User::whereKey($f['collaborator']->id)->update(['role' => UserRole::Student->value]);
        try {
            $f['outline']->createTopic($f['collaborator'], $f['course'], ['title' => 'Denied']);
            $this->fail('A stale role allowed a mutation.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('course_topics', 1);
        }
        $f['course']->additionalCoaches()->detach($f['collaborator']);
        User::whereKey($f['collaborator']->id)->update(['role' => UserRole::Coach->value]);
        $this->expectException(AuthorizationException::class);
        $f['outline']->updateUnit($f['collaborator'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Denied']);
    }

    public function test_reordering_rolls_back_when_a_model_refuses_the_update(): void
    {
        $f = $this->fixture();
        $second = $f['outline']->createUnit($f['owner'], $f['course'], $f['topic'], ['title' => 'Second']);
        CourseUnit::updating(fn (CourseUnit $unit) => $unit->id === $f['unit']->id ? false : null);
        try {
            $f['outline']->updateUnit($f['owner'], $f['course'], $f['topic'], $second, ['position' => 1]);
            $this->fail('A failed save was accepted.');
        } catch (RuntimeException) {
            $this->assertSame([1, 2], $f['topic']->units()->orderBy('position')->pluck('position')->all());
        } finally {
            CourseUnit::flushEventListeners();
        }
    }

    public function test_foreign_keys_course_cascade_and_outline_migration_preserve_courses(): void
    {
        $f = $this->fixture();
        try {
            DB::transaction(fn () => DB::table('course_units')->insert(['course_topic_id' => 999999, 'title' => 'Invalid', 'position' => 1]));
            $this->fail('Missing parent accepted.');
        } catch (QueryException) {
            $this->assertDatabaseCount('course_units', 1);
        }
        $f['course']->delete();
        $this->assertDatabaseCount('course_topics', 0);
        $this->assertDatabaseCount('course_units', 0);
        $other = $this->fixture();
        $images = require database_path('migrations/2026_12_02_000002_add_lesson_images_and_body_format.php');
        $blocks = require database_path('migrations/2026_12_03_000001_add_content_blocks_to_lessons.php');
        $blocks->down();
        $images->down();
        $lessons = require database_path('migrations/2026_12_02_000001_create_lessons_table.php');
        $lessons->down();
        $migration = require database_path('migrations/2026_11_28_000001_create_course_outline_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('course_units'));
        $this->assertDatabaseHas('courses', ['id' => $other['course']->id, 'title' => 'Course outline']);
        $migration->up();
        $lessons->up();
        $images->up();
        $blocks->up();
        $this->assertTrue(Schema::hasTable('course_units'));
        $this->assertDatabaseHas('courses', ['id' => $other['course']->id]);
    }
}
