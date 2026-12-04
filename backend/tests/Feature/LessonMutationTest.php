<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Specialty;
use App\Models\User;
use App\Services\CourseOutlineService;
use App\Services\LessonCreationService;
use App\Services\LessonMutationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class LessonMutationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        Storage::fake('local');
        $users = [];
        foreach (['owner', 'author', 'other', 'outsider', 'student', 'admin'] as $name) {
            $user = new User(['name' => $name, 'email' => $name.'@lesson-mutation.test', 'password' => 'Test-only-password-123']);
            $user->role = match ($name) {
                'student' => UserRole::Student, 'admin' => UserRole::Administrator, default => UserRole::Coach
            };
            $user->save();
            $users[$name] = $user;
        }
        $specialty = Specialty::create(['name' => 'Mutations']);
        $users['owner']->specialties()->attach($specialty);
        $course = new Course;
        $course->forceFill(['title' => 'Course', 'description' => 'Description', 'coach_id' => $users['owner']->id, 'specialty_id' => $specialty->id, 'status' => 'published', 'price' => 0])->save();
        $course->additionalCoaches()->attach([$users['author']->id, $users['other']->id]);
        $course->enrollments()->create(['user_id' => $users['student']->id]);
        $outline = app(CourseOutlineService::class);
        $topic = $outline->createTopic($users['owner'], $course, ['title' => 'Unit']);
        $unit = $outline->createUnit($users['owner'], $course, $topic, ['title' => 'Section']);
        $lesson = app(LessonCreationService::class)->create($users['author'], $course, $topic, $unit, ['title' => 'Lesson', 'body' => 'Original']);
        $base = "/api/v1/courses/{$course->id}/topics/{$topic->id}/units/{$unit->id}";
        $list = $base.'/lessons';
        $path = $list.'/'.$lesson->id;

        return [...$users, ...compact('course', 'topic', 'unit', 'lesson', 'base', 'list', 'path')];
    }

    private function image(string $alt = 'Map'): array
    {
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $bytes = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0)).$chunk('IDAT', gzcompress("\0\0\0\0")).$chunk('IEND', '');

        return ['file' => UploadedFile::fake()->createWithContent('map.png', $bytes), 'alt' => $alt];
    }

    public static function actors(): array
    {
        return [['owner', true], ['author', true], ['admin', true], ['other', false], ['outsider', false], ['student', false]];
    }

    #[DataProvider('actors')]
    public function test_capabilities_and_mutations_follow_current_responsibility_or_own_authorship(string $role, bool $allowed): void
    {
        $f = $this->fixture();
        $this->actingAs($f[$role], 'web');
        if ($role !== 'outsider') {
            $this->getJson($f['list'])->assertOk()->assertJsonPath('data.0.can_edit', $allowed)->assertJsonPath('data.0.can_delete', $allowed);
        }
        $response = $this->patchJson($f['path'], ['title' => 'Updated']);
        if ($allowed) {
            $response->assertOk()->assertJsonPath('data.author.id', $f['author']->id)->assertJsonPath('data.id', $f['lesson']->id);
            $this->deleteJson($f['path'])->assertNoContent();
            $this->assertDatabaseMissing('lessons', ['id' => $f['lesson']->id]);
        } else {
            $response->assertForbidden();
            $this->deleteJson($f['path'])->assertForbidden();
            $this->assertDatabaseHas('lessons', ['id' => $f['lesson']->id, 'title' => 'Lesson']);
        }
    }

    public function test_legacy_partial_edits_preserve_unsent_fields_and_effective_no_ops_preserve_dates(): void
    {
        $f = $this->fixture();
        $original = $f['lesson']->updated_at->toISOString();
        $this->travel(2)->minutes();
        $this->actingAs($f['author'], 'web')->patchJson($f['path'], ['title' => 'Lesson'])->assertOk();
        $this->assertSame($original, $f['lesson']->fresh()->updated_at->toISOString());
        $this->patchJson($f['path'], ['video_url' => 'https://youtu.be/M7lc1UVf-VE'])->assertOk()
            ->assertJsonPath('data.body', 'Original')->assertJsonPath('data.video.provider', 'youtube');
        $this->patchJson($f['path'], ['body' => null])->assertOk()->assertJsonPath('data.body', null);
        $this->patchJson($f['path'], ['video_url' => null])->assertUnprocessable()->assertJsonValidationErrors('content');
        $this->assertNotNull($f['lesson']->fresh()->video_url);
        $this->patchJson($f['path'], [])->assertUnprocessable();
        foreach (['author_id', 'course_id', 'course_topic_id', 'course_unit_id', 'id', 'position'] as $field) {
            $this->patchJson($f['path'], ['title' => 'Denied', $field => 999])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
    }

    public function test_blocks_retain_owned_files_replace_remove_and_reorder_content_atomically(): void
    {
        $f = $this->fixture();
        $item = app(LessonCreationService::class)->create($f['author'], $f['course'], $f['topic'], $f['unit'], [
            'title' => 'Images', 'blocks' => [['type' => 'image', 'image_index' => 0], ['type' => 'image', 'image_index' => 1]],
            'images' => [$this->image('First'), $this->image('Second')],
        ]);
        [$first, $second] = $item->images->all();
        $path = $f['list'].'/'.$item->id;
        $blocks = [['type' => 'video', 'video_url' => 'https://vimeo.com/76979871'], ['type' => 'image', 'image_index' => 0], ['type' => 'text', 'body' => '**Text**'], ['type' => 'image', 'image_id' => $second->id, 'alt' => 'Updated map']];
        $response = $this->actingAs($f['author'], 'web')->post($path, ['_method' => 'PATCH', 'blocks' => json_encode($blocks), 'images' => [$this->image('New map')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.content_mode', 'blocks')->assertJsonPath('data.blocks.0.video.provider', 'vimeo')
            ->assertJsonPath('data.blocks.1.image.alt', 'New map')->assertJsonPath('data.blocks.3.image.id', $second->id)
            ->assertJsonPath('data.blocks.3.image.alt', 'Updated map')->assertJsonPath('data.author.id', $f['author']->id);
        Storage::disk('local')->assertMissing($first->path);
        Storage::disk('local')->assertExists($second->path);
        $this->assertCount(2, $item->fresh()->images);
        $this->assertNotSame($second->id, $response->json('data.blocks.1.image.id'));
        $this->patchJson($path, ['body' => 'Would flatten blocks'])->assertConflict();
        $this->patchJson($path, ['title' => 'New title'])->assertOk()->assertJsonPath('data.blocks', $response->json('data.blocks'));
    }

    public function test_image_references_and_combined_limits_cannot_borrow_other_lesson_files(): void
    {
        $f = $this->fixture();
        $foreign = app(LessonCreationService::class)->create($f['author'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Other', 'images' => [$this->image()]]);
        $this->actingAs($f['owner'], 'web')->patchJson($f['path'], ['blocks' => [['type' => 'image', 'image_id' => $foreign->images->first()->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('blocks.0.image_id');
        $this->patchJson($f['path'], ['blocks' => [['type' => 'image', 'image_index' => 0]]])->assertUnprocessable();
        $this->post($f['path'], ['_method' => 'PATCH', 'blocks' => json_encode([['type' => 'text', 'body' => 'Text']]), 'images' => [$this->image()]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('images');
        Storage::disk('local')->assertExists($foreign->images->first()->path);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame('Original', $f['lesson']->fresh()->body);
    }

    public function test_same_block_document_and_image_description_are_no_ops(): void
    {
        $f = $this->fixture();
        $item = app(LessonCreationService::class)->create($f['author'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Map', 'blocks' => [['type' => 'image', 'image_index' => 0]], 'images' => [$this->image()]]);
        $original = $item->updated_at->toISOString();
        $this->travel(2)->minutes();
        $path = $f['list'].'/'.$item->id;
        $block = ['type' => 'image', 'image_id' => $item->images->first()->id, 'alt' => 'Map'];
        $this->actingAs($f['author'], 'web')->patchJson($path, ['blocks' => [$block]])->assertOk();
        $this->assertSame($original, $item->fresh()->updated_at->toISOString());
        $block['alt'] = 'New description';
        $this->patchJson($path, ['blocks' => [$block]])->assertOk()->assertJsonPath('data.blocks.0.image.alt', 'New description');
        $this->assertNotSame($original, $item->fresh()->updated_at->toISOString());
    }

    public function test_owned_and_new_images_share_the_limit_and_duplicate_descriptions_are_consistent(): void
    {
        $f = $this->fixture();
        $item = app(LessonCreationService::class)->create($f['author'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Maps', 'images' => [$this->image('First'), $this->image('Second')]]);
        [$first, $second] = $item->images->all();
        $path = $f['list'].'/'.$item->id;
        $blocks = [['type' => 'image', 'image_id' => $first->id], ['type' => 'image', 'image_id' => $second->id], ['type' => 'image', 'image_index' => 0], ['type' => 'image', 'image_index' => 1]];
        $this->actingAs($f['owner'], 'web')->post($path, ['_method' => 'PATCH', 'blocks' => json_encode($blocks), 'images' => [$this->image(), $this->image()]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('images');
        $this->patchJson($path, ['blocks' => [['type' => 'image', 'image_id' => $first->id, 'alt' => 'One'], ['type' => 'image', 'image_id' => $first->id, 'alt' => 'Two']]])
            ->assertUnprocessable()->assertJsonValidationErrors('blocks.1.alt');
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->assertCount(2, $item->fresh()->images);
    }

    public function test_author_loses_write_access_after_role_change_even_with_a_saved_actor(): void
    {
        $f = $this->fixture();
        User::whereKey($f['author']->id)->update(['role' => UserRole::Student->value]);
        $this->expectException(AuthorizationException::class);
        app(LessonMutationService::class)->update($f['author'], $f['course'], $f['topic'], $f['unit'], $f['lesson'], ['title' => 'Denied']);
    }

    public function test_cleanup_failure_does_not_turn_confirmed_deletion_into_an_error(): void
    {
        $f = $this->fixture();
        $item = app(LessonCreationService::class)->create($f['author'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Maps', 'images' => [$this->image(), $this->image()]]);
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('delete')->twice()->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        Log::spy();
        $this->actingAs($f['owner'], 'web')->deleteJson($f['list'].'/'.$item->id)->assertNoContent();
        $this->assertDatabaseMissing('lessons', ['id' => $item->id]);
        $this->assertDatabaseCount('lesson_images', 0);
        Log::shouldHaveReceived('error')->twice();
    }

    public function test_mutations_require_csrf_and_current_role_team_and_parent(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['author'], 'web');
        $this->app->instance('env', 'local');
        $this->patchJson($f['path'], ['title' => 'Denied'])->assertStatus(419);
        $this->deleteJson($f['path'])->assertStatus(419);
        $this->withSession(['_token' => 'test-only-token'])->withHeader('X-CSRF-TOKEN', 'test-only-token')
            ->patchJson($f['path'], ['title' => 'Allowed'])->assertOk();
        $f['course']->additionalCoaches()->detach($f['author']);
        $this->expectException(AuthorizationException::class);
        app(LessonMutationService::class)->delete($f['author'], $f['course'], $f['topic'], $f['unit'], $f['lesson']);
    }

    public function test_scoped_bindings_and_direct_service_revalidate_lesson_parents(): void
    {
        $f = $this->fixture();
        $other = app(CourseOutlineService::class)->createUnit($f['owner'], $f['course'], $f['topic'], ['title' => 'Other section']);
        $path = str_replace('/units/'.$f['unit']->id, '/units/'.$other->id, $f['path']);
        $this->actingAs($f['admin'], 'web')->patchJson($path, ['title' => 'Denied'])->assertNotFound();
        $this->deleteJson($path)->assertNotFound();
        $this->expectException(ModelNotFoundException::class);
        app(LessonMutationService::class)->update($f['admin'], $f['course'], $f['topic'], $other, $f['lesson'], ['title' => 'Denied']);
    }

    public function test_update_failure_preserves_old_files_and_cleans_new_uploads(): void
    {
        $f = $this->fixture();
        $item = app(LessonCreationService::class)->create($f['author'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Map', 'images' => [$this->image()]]);
        $original = $item->images->first()->path;
        Lesson::updating(static fn () => false);
        try {
            app(LessonMutationService::class)->update($f['author'], $f['course'], $f['topic'], $f['unit'], $item, [
                'blocks' => [['type' => 'image', 'image_index' => 0]], 'images' => [$this->image('Replacement')],
            ]);
            $this->fail('A failed save was accepted.');
        } catch (RuntimeException) {
            $this->assertSame([$original], Storage::disk('local')->allFiles());
            $this->assertNull($item->fresh()->content_blocks);
            $this->assertSame($original, $item->fresh()->images->first()->path);
        } finally {
            Lesson::flushEventListeners();
        }
    }

    public function test_delete_removes_images_renumbers_siblings_and_unblocks_empty_section(): void
    {
        $f = $this->fixture();
        $second = app(LessonCreationService::class)->create($f['author'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Second', 'images' => [$this->image()]]);
        $path = $second->images->first()->path;
        $this->actingAs($f['owner'], 'web')->deleteJson($f['path'])->assertNoContent();
        $this->assertSame(1, $second->fresh()->position);
        $this->deleteJson($f['list'].'/'.$second->id)->assertNoContent();
        Storage::disk('local')->assertMissing($path);
        $this->deleteJson($f['base'])->assertNoContent();
        $this->assertDatabaseCount('lesson_images', 0);
    }

    public function test_failed_delete_or_sibling_save_preserves_rows_and_files(): void
    {
        $f = $this->fixture();
        $second = app(LessonCreationService::class)->create($f['author'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Second', 'images' => [$this->image()]]);
        Lesson::updating(static fn () => false);
        try {
            app(LessonMutationService::class)->delete($f['owner'], $f['course'], $f['topic'], $f['unit'], $f['lesson']);
            $this->fail('A failed reordering was accepted.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('lessons', ['id' => $f['lesson']->id]);
            $this->assertSame(2, $second->fresh()->position);
        } finally {
            Lesson::flushEventListeners();
        }
        Lesson::deleting(static fn () => false);
        try {
            app(LessonMutationService::class)->delete($f['owner'], $f['course'], $f['topic'], $f['unit'], $second);
            $this->fail('A failed deletion was accepted.');
        } catch (RuntimeException) {
            Storage::disk('local')->assertExists($second->images->first()->path);
            $this->assertDatabaseHas('lessons', ['id' => $second->id]);
        } finally {
            Lesson::flushEventListeners();
        }
    }
}
