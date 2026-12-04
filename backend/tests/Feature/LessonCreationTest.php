<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Specialty;
use App\Models\User;
use App\Services\CourseOutlineService;
use App\Services\LessonCreationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class LessonCreationTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role = UserRole::Coach): User
    {
        $user = new User(['name' => 'Lesson '.User::count(), 'email' => 'lesson'.User::count().'@example.test', 'password' => 'Test-only-password-123']);
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function fixture(): array
    {
        $owner = $this->user();
        $coach = $this->user();
        $admin = $this->user(UserRole::Administrator);
        $student = $this->user(UserRole::Student);
        $specialty = Specialty::create(['name' => 'Lesson '.Specialty::count()]);
        $owner->specialties()->attach($specialty);
        $coach->specialties()->attach($specialty);
        $course = new Course;
        $course->forceFill(['title' => 'Lesson course', 'description' => 'Description', 'coach_id' => $owner->id, 'specialty_id' => $specialty->id, 'status' => 'published', 'price' => 0])->save();
        $course->additionalCoaches()->attach($coach);
        $course->enrollments()->create(['user_id' => $student->id]);
        $outline = app(CourseOutlineService::class);
        $topic = $outline->createTopic($owner, $course, ['title' => 'Unit']);
        $unit = $outline->createUnit($owner, $course, $topic, ['title' => 'Section']);
        $base = "/api/v1/courses/{$course->id}/topics/{$topic->id}/units/{$unit->id}";
        $path = $base.'/lessons';

        return compact('owner', 'coach', 'admin', 'student', 'course', 'topic', 'unit', 'base', 'path');
    }

    public function test_creation_is_for_the_current_teaching_team_and_author_is_the_actor(): void
    {
        $f = $this->fixture();
        foreach ([$f['owner'], $f['coach'], $f['admin']] as $index => $actor) {
            $this->actingAs($actor, 'web')->postJson($f['path'], ['title' => 'Lesson '.$index, 'body' => 'Real educational content'])
                ->assertCreated()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('data.author.id', $actor->id)->assertJsonPath('data.position', $index + 1)
                ->assertJsonPath('data.body', 'Real educational content')->assertJsonPath('data.video', null)
                ->assertJsonMissingPath('data.author.email')->assertJsonMissingPath('data.course_unit_id');
        }
        $this->actingAs($f['student'], 'web')->postJson($f['path'], ['title' => 'Denied', 'body' => 'Text'])->assertForbidden();
        $this->actingAs($this->user(), 'web')->postJson($f['path'], ['title' => 'Denied', 'body' => 'Text'])->assertForbidden();
        $this->assertDatabaseCount('lessons', 3);
    }

    public function test_lists_are_private_paginated_and_follow_live_enrollment_and_catalog_access(): void
    {
        $f = $this->fixture();
        $this->getJson($f['path'])->assertUnauthorized();
        $this->head($f['path'])->assertUnauthorized()->assertContent('');
        $this->postJson($f['path'], ['title' => 'Denied', 'body' => 'Text'])->assertUnauthorized();
        foreach ([1, 2] as $i) {
            app(LessonCreationService::class)->create($f['owner'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Lesson '.$i, 'body' => 'Text']);
        }
        $this->actingAs($this->user(UserRole::Student), 'web')->getJson($f['path'])->assertNotFound();
        $this->actingAs($f['student'], 'web')->getJson($f['path'].'?page=2&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.position', 2)
            ->assertJsonPath('context.unit.title', 'Section')->assertJsonPath('context.can_create', false)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->head($f['path'])->assertOk()->assertContent('');
        $f['student']->forceFill(['role' => UserRole::Coach])->save();
        $this->actingAs($f['student']->fresh(), 'web')->getJson($f['path'])->assertOk()->assertJsonPath('context.can_create', false);
        $f['course']->forceFill(['status' => 'draft'])->save();
        $this->getJson($f['path'])->assertNotFound();
        $this->actingAs($f['owner'], 'web')->getJson($f['path'])->assertOk()->assertJsonPath('context.can_create', true);
        $f['course']->forceFill(['status' => 'published'])->save();
        $f['course']->enrollments()->delete();
        $this->actingAs($f['student']->fresh(), 'web')->getJson($f['path'])->assertNotFound();
    }

    #[DataProvider('videoLinks')]
    public function test_video_links_are_normalized_without_accepting_arbitrary_embed_sources(string $url, ?string $expected): void
    {
        $f = $this->fixture();
        $response = $this->actingAs($f['owner'], 'web')->postJson($f['path'], ['title' => 'Video', 'video_url' => $url]);
        if ($expected === null) {
            $response->assertUnprocessable()->assertJsonValidationErrors('video_url');
            $this->assertDatabaseCount('lessons', 0);
        } else {
            $response->assertCreated()->assertJsonPath('data.video.embed_url', $expected);
            $this->assertSame($response->json('data.video.url'), Lesson::firstOrFail()->video_url);
        }
    }

    public static function videoLinks(): array
    {
        return [
            ['https://youtu.be/M7lc1UVf-VE?autoplay=1', 'https://www.youtube-nocookie.com/embed/M7lc1UVf-VE'],
            ['https://www.youtube.com/watch?v=M7lc1UVf-VE&origin=https://evil.example', 'https://www.youtube-nocookie.com/embed/M7lc1UVf-VE'],
            ['https://www.youtube.com/shorts/M7lc1UVf-VE', 'https://www.youtube-nocookie.com/embed/M7lc1UVf-VE'],
            ['https://vimeo.com/76979871', 'https://player.vimeo.com/video/76979871'],
            ['https://vimeo.com/76979871/abcdef1234', 'https://player.vimeo.com/video/76979871?h=abcdef1234'],
            ['https://player.vimeo.com/video/76979871?h=abcdef1234&autoplay=1', 'https://player.vimeo.com/video/76979871?h=abcdef1234'],
            ['javascript:alert(1)', null], ['https://youtube.com.evil.example/watch?v=M7lc1UVf-VE', null],
            ['https://youtube.com@evil.example/watch?v=M7lc1UVf-VE', null], ['https://evil.example@youtube.com/watch?v=M7lc1UVf-VE', null],
            ['http://youtube.com/watch?v=M7lc1UVf-VE', null], ['https://youtube.com:444/watch?v=M7lc1UVf-VE', null],
            ['https://youtube.com/watch?v[]=M7lc1UVf-VE', null], ['https://vimeo.com/76979871?h[]=bad', null],
            ['<iframe src="https://youtube.com/embed/M7lc1UVf-VE"></iframe>', null],
        ];
    }

    public function test_empty_content_invalid_fields_and_forged_author_or_parent_are_rejected(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner'], 'web');
        foreach ([['title' => 'Empty'], ['title' => 'Whitespace', 'body' => ' '], ['title' => str_repeat('a', 151), 'body' => 'Text'],
            ['title' => 'Invalid', 'body' => []], ['title' => 'Invalid', 'body' => str_repeat('a', 30001)],
            ['title' => 'Forged', 'body' => 'Text', 'author_id' => $f['coach']->id],
            ['title' => 'Forged', 'body' => 'Text', 'course_unit_id' => $f['unit']->id],
            ['title' => 'Forged', 'body' => 'Text', 'position' => 12]] as $body) {
            $this->postJson($f['path'], $body)->assertUnprocessable();
        }
        $this->getJson($f['path'].'?page=0')->assertUnprocessable();
        $this->getJson($f['path'].'?per_page=101')->assertUnprocessable();
        $this->assertDatabaseCount('lessons', 0);
    }

    public function test_parent_binding_and_service_do_not_accept_another_courses_section(): void
    {
        $a = $this->fixture();
        $b = $this->fixture();
        $path = str_replace('/units/'.$a['unit']->id, '/units/'.$b['unit']->id, $a['path']);
        $this->actingAs($a['admin'], 'web')->getJson($path)->assertNotFound();
        $this->postJson($path, ['title' => 'Wrong parent', 'body' => 'Text'])->assertNotFound();
        $this->expectException(ModelNotFoundException::class);
        app(LessonCreationService::class)->create($a['admin'], $a['course'], $a['topic'], $b['unit'], ['title' => 'Wrong', 'body' => 'Text']);
    }

    public function test_csrf_is_required_and_the_service_rechecks_current_teaching_membership(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['coach'], 'web');
        $this->app->instance('env', 'local');
        $this->postJson($f['path'], ['title' => 'Denied', 'body' => 'Text'])->assertStatus(419);
        $this->withSession(['_token' => 'lesson-test-token'])->withHeader('X-CSRF-TOKEN', 'lesson-test-token')
            ->postJson($f['path'], ['title' => 'Allowed', 'body' => 'Text'])->assertCreated();
        $f['course']->additionalCoaches()->detach($f['coach']);
        $this->expectException(AuthorizationException::class);
        app(LessonCreationService::class)->create($f['coach'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Stale', 'body' => 'Text']);
    }

    public function test_sections_with_lessons_cannot_be_deleted_and_course_deletion_cascades(): void
    {
        $f = $this->fixture();
        app(LessonCreationService::class)->create($f['owner'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Lesson', 'body' => 'Text']);
        $this->actingAs($f['admin'], 'web')->deleteJson($f['base'])->assertConflict();
        $this->getJson(substr($f['base'], 0, strrpos($f['base'], '/')))->assertOk()->assertJsonPath('data.0.lessons_count', 1);
        $this->deleteJson('/api/v1/courses/'.$f['course']->id)->assertNoContent();
        $this->assertDatabaseCount('lessons', 0);
    }

    public function test_failed_insert_rolls_back_and_lesson_migration_does_not_change_outline_rows(): void
    {
        $f = $this->fixture();
        Lesson::creating(static fn () => false);
        try {
            app(LessonCreationService::class)->create($f['owner'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Failure', 'body' => 'Text']);
            $this->fail('A failed save was accepted.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('lessons', 0);
        } finally {
            Lesson::flushEventListeners();
        }
        $images = require database_path('migrations/2026_12_02_000002_add_lesson_images_and_body_format.php');
        $blocks = require database_path('migrations/2026_12_03_000001_add_content_blocks_to_lessons.php');
        $blocks->down();
        $images->down();
        $migration = require database_path('migrations/2026_12_02_000001_create_lessons_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('lessons'));
        $this->assertDatabaseHas('course_units', ['id' => $f['unit']->id, 'title' => 'Section']);
        $migration->up();
        $images->up();
        $blocks->up();
        $this->assertTrue(Schema::hasTable('lessons'));
    }
}
