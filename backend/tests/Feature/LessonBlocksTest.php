<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Specialty;
use App\Models\User;
use App\Services\CourseOutlineService;
use App\Services\LessonCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

final class LessonBlocksTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        Storage::fake('local');
        $owner = new User(['name' => 'Author', 'email' => 'blocks-author@example.test', 'password' => 'Test-only-password-123']);
        $owner->role = UserRole::Coach;
        $owner->save();
        $student = new User(['name' => 'Reader', 'email' => 'blocks-reader@example.test', 'password' => 'Test-only-password-123']);
        $student->role = UserRole::Student;
        $student->save();
        $specialty = Specialty::create(['name' => 'Blocks']);
        $owner->specialties()->attach($specialty);
        $course = new Course;
        $course->forceFill(['title' => 'Blocks course', 'description' => 'Description', 'coach_id' => $owner->id, 'specialty_id' => $specialty->id, 'status' => 'published', 'price' => 0])->save();
        $course->enrollments()->create(['user_id' => $student->id]);
        $outline = app(CourseOutlineService::class);
        $topic = $outline->createTopic($owner, $course, ['title' => 'Unit']);
        $unit = $outline->createUnit($owner, $course, $topic, ['title' => 'Section']);
        $path = "/api/v1/courses/{$course->id}/topics/{$topic->id}/units/{$unit->id}/lessons";

        return compact('owner', 'student', 'course', 'topic', 'unit', 'path');
    }

    private function image(): array
    {
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $bytes = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress("\0\0\0\0")).$chunk('IEND', '');

        return ['file' => UploadedFile::fake()->createWithContent('map.png', $bytes), 'alt' => 'Map'];
    }

    public function test_multipart_preserves_interleaved_repeated_blocks_and_normalizes_each_video(): void
    {
        $f = $this->fixture();
        $blocks = [
            ['type' => 'text', 'body' => '## Preparation'],
            ['type' => 'image', 'image_index' => 0],
            ['type' => 'text', 'body' => '**Angle**'],
            ['type' => 'video', 'video_url' => 'https://youtu.be/M7lc1UVf-VE?unused=value'],
            ['type' => 'image', 'image_index' => 0],
            ['type' => 'video', 'video_url' => 'https://vimeo.com/76979871'],
        ];
        $response = $this->actingAs($f['owner'], 'web')->post($f['path'], [
            'title' => 'Strategy', 'blocks' => json_encode($blocks), 'images' => [$this->image()],
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonCount(6, 'data.blocks')
            ->assertJsonPath('data.blocks.0.body_format', 'markdown')->assertJsonPath('data.blocks.1.image.alt', 'Map')
            ->assertJsonPath('data.blocks.2.body', '**Angle**')->assertJsonPath('data.blocks.3.video.provider', 'youtube')
            ->assertJsonPath('data.blocks.5.video.provider', 'vimeo')->assertJsonPath('data.body', null)
            ->assertJsonPath('data.video', null)->assertJsonMissingPath('data.blocks.1.image.path');
        $this->assertSame($response->json('data.blocks.1.image'), $response->json('data.blocks.4.image'));
        $saved = Lesson::findOrFail($response->json('data.id'));
        $this->assertSame('https://www.youtube.com/watch?v=M7lc1UVf-VE', $saved->content_blocks[3]['video_url']);
        $this->assertSame(['text', 'image', 'text', 'video', 'image', 'video'], array_column($saved->content_blocks, 'type'));
        $this->actingAs($f['student'], 'web')->getJson($f['path'])->assertOk()->assertJsonPath('data.0.blocks', $response->json('data.blocks'));
        $this->postJson($f['path'], ['title' => 'Denied', 'blocks' => [['type' => 'text', 'body' => 'Text']]])->assertForbidden();
    }

    public function test_json_and_existing_lessons_share_a_read_shape_without_rewriting_legacy_text(): void
    {
        $f = $this->fixture();
        $legacy = app(LessonCreationService::class)->create($f['owner'], $f['course'], $f['topic'], $f['unit'], [
            'title' => 'Legacy', 'body' => '**Literal**', 'video_url' => 'https://vimeo.com/76979871', 'images' => [$this->image()],
        ]);
        $this->actingAs($f['owner'], 'web')->postJson($f['path'], ['title' => 'New', 'blocks' => [
            ['type' => 'video', 'video_url' => 'https://vimeo.com/76979871'], ['type' => 'text', 'body' => 'After video', 'body_format' => 'plain'],
        ]])->assertCreated()->assertJsonPath('data.blocks.0.type', 'video')->assertJsonPath('data.blocks.1.body_format', 'plain');
        $this->getJson($f['path'])->assertOk()->assertJsonPath('data.0.body', '**Literal**')
            ->assertJsonPath('data.0.blocks.0.body_format', 'plain')->assertJsonPath('data.0.blocks.1.type', 'image')
            ->assertJsonPath('data.0.blocks.2.type', 'video');
        $this->assertNull($legacy->fresh()->content_blocks);
        $this->assertSame('**Literal**', $legacy->fresh()->body);
    }

    public static function invalidBlocks(): array
    {
        return [
            'empty' => [[]],
            'not list' => [[1 => ['type' => 'text', 'body' => 'Text']]],
            'unknown type' => [[['type' => 'html', 'body' => '<b>Text</b>']]],
            'empty text' => [[['type' => 'text', 'body' => '']]],
            'foreign attributes' => [[['type' => 'text', 'body' => 'Text', 'src' => 'https://external.example/file']]],
            'mixed attributes' => [[['type' => 'text', 'body' => 'Text', 'video_url' => 'https://vimeo.com/76979871']]],
            'invalid link' => [[['type' => 'video', 'video_url' => 'javascript:alert(1)']]],
            'missing upload' => [[['type' => 'image', 'image_index' => 0]]],
            'invalid format' => [[['type' => 'text', 'body' => 'Text', 'body_format' => 'html']]],
            'raw HTML instead of document' => ['<iframe src="https://example.test"></iframe>'],
            'malformed JSON' => ['[{"type":'],
            'too many blocks' => [array_fill(0, 31, ['type' => 'text', 'body' => 'Text'])],
            'total text limit' => [[['type' => 'text', 'body' => str_repeat('a', 15000)], ['type' => 'text', 'body' => str_repeat('b', 15001)]]],
        ];
    }

    #[DataProvider('invalidBlocks')]
    public function test_invalid_documents_do_not_write_lessons(mixed $blocks): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner'], 'web')->postJson($f['path'], ['title' => 'Invalid', 'blocks' => $blocks])->assertUnprocessable();
        $this->assertDatabaseCount('lessons', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_ambiguous_sources_and_unused_uploads_are_rejected(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner'], 'web');
        foreach (['body' => 'Text', 'video_url' => 'https://vimeo.com/76979871', 'body_format' => 'markdown'] as $field => $value) {
            $this->postJson($f['path'], ['title' => 'Invalid', 'blocks' => [['type' => 'text', 'body' => 'Text']], $field => $value])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->post($f['path'], ['title' => 'Unused upload', 'blocks' => json_encode([['type' => 'text', 'body' => 'Text']]), 'images' => [$this->image()]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('images');
        $this->assertDatabaseCount('lessons', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_reversing_block_migration_preserves_existing_lesson_fields(): void
    {
        $f = $this->fixture();
        $lesson = app(LessonCreationService::class)->create($f['owner'], $f['course'], $f['topic'], $f['unit'], ['title' => 'Legacy', 'body' => 'Original']);
        $migration = require database_path('migrations/2026_12_03_000001_add_content_blocks_to_lessons.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('lessons', 'content_blocks'));
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'body' => 'Original']);
        $migration->up();
        $this->assertNull($lesson->fresh()->content_blocks);
    }
}
