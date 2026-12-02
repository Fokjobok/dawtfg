<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonImage;
use App\Models\Specialty;
use App\Models\User;
use App\Services\CourseDeletionService;
use App\Services\CourseOutlineService;
use App\Services\LessonCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class LessonImagesTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        Storage::fake('local');
        $number = User::count();
        $owner = new User(['name' => 'Author', 'email' => "image-owner{$number}@example.test", 'password' => 'Test-only-password-123']);
        $owner->role = UserRole::Coach;
        $owner->save();
        $student = new User(['name' => 'Reader', 'email' => "image-reader{$number}@example.test", 'password' => 'Test-only-password-123']);
        $student->role = UserRole::Student;
        $student->save();
        $specialty = Specialty::create(['name' => 'Images '.Specialty::count()]);
        $owner->specialties()->attach($specialty);
        $course = new Course;
        $course->forceFill(['title' => 'Images course', 'description' => 'Description', 'coach_id' => $owner->id, 'specialty_id' => $specialty->id, 'status' => 'published', 'price' => 0])->save();
        $course->enrollments()->create(['user_id' => $student->id]);
        $outline = app(CourseOutlineService::class);
        $topic = $outline->createTopic($owner, $course, ['title' => 'Unit']);
        $unit = $outline->createUnit($owner, $course, $topic, ['title' => 'Section']);
        $path = "/api/v1/courses/{$course->id}/topics/{$topic->id}/units/{$unit->id}/lessons";

        return compact('owner', 'student', 'course', 'topic', 'unit', 'path');
    }

    private function image(string $name = 'map.png', string $alt = 'Map of the area', int $width = 640, int $height = 320): array
    {
        // Real PNG bytes keep these tests independent of the optional GD extension.
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $bytes = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat("\0", $width * 3), $height))).$chunk('IEND', '');

        return ['file' => UploadedFile::fake()->createWithContent($name, $bytes), 'alt' => $alt];
    }

    public function test_multipart_creates_ordered_private_images_and_preserves_markdown_source(): void
    {
        $f = $this->fixture();
        $response = $this->actingAs($f['owner'], 'web')->post($f['path'], [
            'title' => 'Strategy', 'body' => "## Preparation\n\n**Watch the angle**", 'body_format' => 'markdown',
            'images' => [$this->image(), $this->image('route.jpg', 'Recommended route')],
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.body_format', 'markdown')
            ->assertJsonPath('data.body', "## Preparation\n\n**Watch the angle**")
            ->assertJsonPath('data.images.1.alt', 'Recommended route')->assertJsonCount(2, 'data.images')
            ->assertJsonMissingPath('data.images.0.path');
        $url = $response->json('data.images.0.url');
        $this->assertStringStartsWith($f['path'].'/', $url);
        $image = LessonImage::orderBy('position')->firstOrFail();
        Storage::disk('local')->assertExists($image->path);
        $this->actingAs($f['student'], 'web')->get($url)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $this->head($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->getJson($f['path'])->assertOk()->assertJsonPath('data.0.images.0.url', $url);
    }

    public function test_images_alone_are_content_and_old_json_clients_keep_literal_plain_text(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner'], 'web')->post($f['path'], ['title' => 'Map', 'images' => [$this->image()]], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.body', null)->assertJsonPath('data.body_format', 'plain');
        $this->postJson($f['path'], ['title' => 'Existing client', 'body' => '**Literal asterisks**'])
            ->assertCreated()->assertJsonPath('data.body_format', 'plain')->assertJsonPath('data.images', []);
    }

    public function test_image_access_rechecks_live_enrollment_visibility_and_all_parent_bindings(): void
    {
        $f = $this->fixture();
        $response = $this->actingAs($f['owner'], 'web')->post($f['path'], ['title' => 'Map', 'images' => [$this->image()]], ['Accept' => 'application/json'])->assertCreated();
        $url = $response->json('data.images.0.url');
        $other = app(LessonCreationService::class)->create($f['owner'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Other', 'body' => 'Text']);
        $this->get(str_replace('/lessons/'.$response->json('data.id').'/', '/lessons/'.$other->id.'/', $url))->assertNotFound();
        $otherUnit = app(CourseOutlineService::class)->createUnit($f['owner'], $f['course'], $f['topic'], ['title' => 'Other section']);
        $this->get(str_replace('/units/'.$f['unit']->id.'/', '/units/'.$otherUnit->id.'/', $url))->assertNotFound();
        $this->actingAs($f['student'], 'web');
        $f['course']->status = 'draft';
        $f['course']->save();
        $this->get($url)->assertNotFound();
        $this->actingAs($f['owner'], 'web')->get($url)->assertOk();
        $f['course']->status = 'published';
        $f['course']->save();
        $f['course']->enrollments()->delete();
        $this->actingAs($f['student'], 'web')->get($url)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_invalid_files_limits_alternatives_and_format_are_rejected_without_writing(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner'], 'web');
        $inputs = [
            ['images' => [$this->image(), $this->image(), $this->image(), $this->image()]],
            ['images' => [['file' => UploadedFile::fake()->createWithContent('bad.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'), 'alt' => 'Invalid']]],
            ['images' => [$this->image('wide.png', 'Wide', 4097, 10)]],
            ['images' => [['file' => $this->image()['file']->size(2049), 'alt' => 'Large']]],
            ['images' => [$this->image('map.png', '')]],
            ['images' => [$this->image('map.png', str_repeat('a', 181))]],
            ['images' => [[...$this->image(), 'path' => 'forged.png']]],
            ['body_format' => 'html'], ['images' => []],
        ];
        foreach ($inputs as $input) {
            $this->post($f['path'], ['title' => 'Invalid', 'body' => 'Text', ...$input], ['Accept' => 'application/json'])->assertUnprocessable();
        }
        $this->assertDatabaseCount('lessons', 0);
        $this->assertDatabaseCount('lesson_images', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_students_and_requests_without_csrf_cannot_upload_images(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['student'], 'web')->post($f['path'], ['title' => 'Denied', 'images' => [$this->image()]], ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($f['owner'], 'web');
        $this->app->instance('env', 'local');
        $this->post($f['path'], ['title' => 'Denied', 'images' => [$this->image()]], ['Accept' => 'application/json'])->assertStatus(419);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_image_save_failure_rolls_back_lesson_and_cleans_all_uploaded_bytes(): void
    {
        $f = $this->fixture();
        LessonImage::creating(fn (LessonImage $image) => $image->position === 2 ? false : null);
        try {
            app(LessonCreationService::class)->create($f['owner'], $f['course'], $f['topic'], $f['unit'], [
                'title' => 'Failure', 'images' => [$this->image(), $this->image()],
            ]);
            $this->fail('A failed image insert was accepted.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('lessons', 0);
            $this->assertDatabaseCount('lesson_images', 0);
            $this->assertSame([], Storage::disk('local')->allFiles());
        } finally {
            LessonImage::flushEventListeners();
        }
    }

    public function test_course_delete_removes_images_only_after_database_success(): void
    {
        $f = $this->fixture();
        $lesson = app(LessonCreationService::class)->create($f['owner'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Map', 'images' => [$this->image()]]);
        $path = $lesson->images->first()->path;
        Course::deleting(static fn () => false);
        try {
            try {
                app(CourseDeletionService::class)->delete($f['owner'], $f['course']);
                $this->fail('A failed course deletion was accepted.');
            } catch (RuntimeException) {
                Storage::disk('local')->assertExists($path);
                $this->assertDatabaseCount('lesson_images', 1);
            }
        } finally {
            Course::flushEventListeners();
        }
        $this->actingAs($f['owner'], 'web')->deleteJson('/api/v1/courses/'.$f['course']->id)->assertNoContent();
        $this->assertDatabaseCount('lesson_images', 0);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_image_migration_reversal_preserves_existing_lesson_text(): void
    {
        $f = $this->fixture();
        $lesson = app(LessonCreationService::class)->create($f['owner'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Plain', 'body' => '**Literal**']);
        $migration = require database_path('migrations/2026_12_02_000002_add_lesson_images_and_body_format.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('lesson_images'));
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'body' => '**Literal**']);
        $migration->up();
        $this->assertSame('plain', Lesson::findOrFail($lesson->id)->body_format);
    }
}
