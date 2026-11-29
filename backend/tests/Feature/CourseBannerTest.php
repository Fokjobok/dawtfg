<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Specialty;
use App\Models\User;
use App\Services\CourseCreationService;
use App\Services\CourseUpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class CourseBannerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function user(UserRole $role = UserRole::Coach): User
    {
        $user = new User(['name' => 'Coach '.User::count(), 'email' => 'banner'.User::count().'@example.test', 'password' => 'Test-only-password-123']);
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function png(int $width = 2100, int $height = 900): string
    {
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat("\0", $width * 3), $height))).$chunk('IEND', '');
    }

    private function image(int $width = 2100, int $height = 900): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('original-banner.png', $this->png($width, $height));
    }

    private function fixture(string $status = 'draft'): array
    {
        $owner = $this->user();
        $specialty = Specialty::create(['name' => 'Banner specialty']);
        $owner->specialties()->attach($specialty);
        $details = ['title' => 'Banner course', 'description' => 'Description.', 'specialty_id' => $specialty->id, 'price' => '0.00', 'status' => $status];
        $course = app(CourseCreationService::class)->create($owner, [
            ...$details, 'cover' => $this->image(200, 100), 'banner' => $this->image(),
        ]);

        return compact('owner', 'course', 'details');
    }

    private function bannerUrl(Course $course): string
    {
        return '/api/v1/courses/'.$course->id.'/banner?v='.substr(hash('sha256', $course->banner_path), 0, 16);
    }

    public function test_creation_stores_an_independent_private_banner_and_only_exposes_its_url(): void
    {
        $f = $this->fixture('published');
        $response = $this->actingAs($f['owner'])->post('/api/v1/courses', [
            ...$f['details'], 'banner' => $this->image(),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.cover_url', null)
            ->assertJsonMissingPath('data.banner_path');
        $course = Course::findOrFail($response->json('data.id'));
        $this->assertStringStartsWith('courses/banners/', $course->banner_path);
        $this->assertNotSame('original-banner.png', basename($course->banner_path));
        $response->assertJsonPath('data.banner_url', $this->bannerUrl($course));
        Storage::disk('local')->assertExists($course->banner_path);
        $this->getJson('/api/v1/catalog/courses/'.$course->id)->assertOk()
            ->assertJsonPath('data.banner_url', $this->bannerUrl($course))->assertJsonPath('data.cover_url', null)
            ->assertJsonMissingPath('data.banner_path');
        $this->getJson('/api/v1/courses')->assertOk()->assertJsonMissingPath('data.0.banner_url');
    }

    public function test_banner_is_optional_and_legacy_courses_keep_their_cover(): void
    {
        $f = $this->fixture('published');
        $course = app(CourseCreationService::class)->create($f['owner'], [...$f['details'], 'cover' => $this->image(200, 100)]);
        $this->getJson('/api/v1/catalog/courses/'.$course->id)->assertOk()->assertJsonPath('data.banner_url', null)
            ->assertJsonPath('data.cover_url', '/api/v1/courses/'.$course->id.'/cover');
        $this->assertNull($course->banner_path);
        Storage::disk('local')->assertExists($course->cover_path);
    }

    #[DataProvider('editors')]
    public function test_owner_collaborator_and_admin_can_replace_and_remove_only_the_banner(string $editor): void
    {
        $f = $this->fixture();
        $actor = $f['owner'];
        if ($editor === 'collaborator') {
            $actor = $this->user();
            $actor->specialties()->attach($f['course']->specialty_id);
            $f['course']->additionalCoaches()->attach($actor);
        } elseif ($editor === 'admin') {
            $actor = $this->user(UserRole::Administrator);
        }
        $course = $f['course'];
        $oldBanner = $course->banner_path;
        $oldUrl = $this->bannerUrl($course);
        $path = '/api/v1/courses/'.$course->id;
        $this->actingAs($actor)->post($path, ['_method' => 'PATCH', 'banner' => $this->image(2800, 1200)], ['Accept' => 'application/json'])->assertOk();
        $current = $course->fresh();
        $this->assertNotSame($oldUrl, $this->bannerUrl($current));
        Storage::disk('local')->assertMissing($oldBanner);
        Storage::disk('local')->assertExists($current->banner_path);
        Storage::disk('local')->assertExists($course->cover_path);
        $this->assertSame($course->cover_path, $current->cover_path);
        $this->getJson($path)->assertOk()->assertJsonPath('data.banner_url', $this->bannerUrl($current));
        $this->patchJson($path, ['remove_banner' => true])->assertOk()->assertJsonPath('data.banner_url', null);
        Storage::disk('local')->assertMissing($current->banner_path);
        Storage::disk('local')->assertExists($course->cover_path);
        $this->patchJson($path, ['remove_banner' => true])->assertOk()->assertJsonPath('data.banner_url', null);
    }

    public static function editors(): array
    {
        return [['owner'], ['collaborator'], ['admin']];
    }

    public function test_other_edits_preserve_the_banner_and_clearing_the_cover_does_not_clear_it(): void
    {
        $f = $this->fixture();
        $course = $f['course'];
        $path = '/api/v1/courses/'.$course->id;
        $this->actingAs($f['owner'])->patchJson($path, ['level' => 'advanced', 'remove_cover' => true])->assertOk()
            ->assertJsonPath('data.cover_url', null)->assertJsonPath('data.banner_url', $this->bannerUrl($course));
        Storage::disk('local')->assertExists($course->banner_path);
        Storage::disk('local')->assertMissing($course->cover_path);
    }

    public function test_published_banner_has_public_get_head_and_security_headers(): void
    {
        $f = $this->fixture('published');
        $path = $this->bannerUrl($f['course']);
        $this->get($path)->assertOk()->assertStreamedContent($this->png())
            ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $this->head($path)->assertOk()->assertStreamedContent('');
        $f['course']->coach->specialties()->detach();
        $this->getJson($path)->assertUnauthorized();
        $this->actingAs($this->user(UserRole::Student))->getJson($path)->assertForbidden();
    }

    public function test_draft_banners_remain_private_and_unauthorized_changes_do_not_touch_files(): void
    {
        $f = $this->fixture();
        $course = $f['course'];
        $path = '/api/v1/courses/'.$course->id;
        $this->getJson($this->bannerUrl($course))->assertUnauthorized();
        $this->post($path, ['_method' => 'PATCH', 'banner' => $this->image()], ['Accept' => 'application/json'])->assertUnauthorized();
        $this->actingAs($this->user(UserRole::Student))->getJson($this->bannerUrl($course))->assertForbidden();
        $this->patchJson($path, ['remove_banner' => true])->assertForbidden();
        $this->actingAs($this->user())->post($path, ['_method' => 'PATCH', 'banner' => $this->image()], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame($course->banner_path, $course->fresh()->banner_path);
        $this->assertCount(2, Storage::disk('local')->allFiles());
        Storage::disk('local')->assertExists($course->banner_path);
    }

    public function test_csrf_is_required_for_banner_creation_and_multipart_replacement(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner']);
        $this->app->instance('env', 'local');
        $this->post('/api/v1/courses', [...$f['details'], 'banner' => $this->image()], ['Accept' => 'application/json'])->assertStatus(419);
        $path = '/api/v1/courses/'.$f['course']->id;
        $this->post($path, ['_method' => 'PATCH', 'banner' => $this->image()], ['Accept' => 'application/json'])->assertStatus(419);
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->withSession(['_token' => 'banner-test-token'])->withHeader('X-CSRF-TOKEN', 'banner-test-token')
            ->post($path, ['_method' => 'PATCH', 'banner' => $this->image()], ['Accept' => 'application/json'])->assertOk();
    }

    public function test_invalid_files_sizes_dimensions_ratio_and_internal_paths_are_rejected(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner']);
        foreach ([
            UploadedFile::fake()->createWithContent('fake.jpg', '<?php echo "not an image";'),
            UploadedFile::fake()->createWithContent('banner.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
            UploadedFile::fake()->createWithContent('large.png', $this->png().str_repeat('x', 2 * 1024 * 1024)),
            $this->image(4200, 1800), $this->image(2100, 2100), $this->image(200, 100),
        ] as $image) {
            $this->post('/api/v1/courses', [...$f['details'], 'banner' => $image], ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('banner');
            $this->post('/api/v1/courses/'.$f['course']->id, ['_method' => 'PATCH', 'banner' => $image], ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('banner');
        }
        $this->post('/api/v1/courses/'.$f['course']->id, ['_method' => 'PATCH', 'banner' => $this->image(), 'remove_banner' => '1'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('banner');
        $this->patchJson('/api/v1/courses/'.$f['course']->id, ['banner_path' => 'arbitrary/path'])->assertUnprocessable()->assertJsonValidationErrors('banner_path');
        $this->postJson('/api/v1/courses', [...$f['details'], 'banner_path' => 'arbitrary/path'])->assertUnprocessable()->assertJsonValidationErrors('banner_path');
        $this->assertDatabaseCount('courses', 1);
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    #[DataProvider('databaseFailures')]
    public function test_database_failures_clean_both_new_images_and_preserve_originals(bool $throw): void
    {
        $f = $this->fixture();
        $course = $f['course'];
        $originalFiles = Storage::disk('local')->allFiles();
        Course::updating(function () use ($throw) {
            if ($throw) {
                throw new RuntimeException('Test-only update failure.');
            }

            return false;
        });
        try {
            app(CourseUpdateService::class)->update($f['owner'], $course, ['cover' => $this->image(200, 100), 'banner' => $this->image()]);
            $this->fail('Failed update was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame($throw ? 'Test-only update failure.' : 'Unable to update the course.', $exception->getMessage());
        } finally {
            Course::flushEventListeners();
        }
        $this->assertSame($originalFiles, Storage::disk('local')->allFiles());
        $this->assertSame($course->banner_path, $course->fresh()->banner_path);
        Course::creating(function () use ($throw) {
            if ($throw) {
                throw new RuntimeException('Test-only create failure.');
            }

            return false;
        });
        try {
            app(CourseCreationService::class)->create($f['owner'], [...$f['details'], 'cover' => $this->image(200, 100), 'banner' => $this->image()]);
            $this->fail('Failed creation was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame($throw ? 'Test-only create failure.' : 'Unable to create the course.', $exception->getMessage());
        } finally {
            Course::flushEventListeners();
        }
        $this->assertSame($originalFiles, Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('courses', 1);
    }

    public function test_banner_storage_failure_cleans_up_a_cover_already_uploaded(): void
    {
        $f = $this->fixture();
        $files = Storage::disk('local')->allFiles();
        $banner = Mockery::mock(UploadedFile::class);
        $banner->shouldReceive('store')->once()->with('courses/banners', 'local')->andReturn(false);
        try {
            app(CourseCreationService::class)->create($f['owner'], [...$f['details'], 'cover' => $this->image(200, 100), 'banner' => $banner]);
            $this->fail('Banner storage failure was ignored.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to store the course banner.', $exception->getMessage());
        }
        $this->assertSame($files, Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('courses', 1);
    }

    public function test_deleting_a_course_removes_both_images_after_commit(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner'])->deleteJson('/api/v1/courses/'.$f['course']->id)->assertNoContent();
        Storage::disk('local')->assertMissing([$f['course']->cover_path, $f['course']->banner_path]);
        $this->assertDatabaseMissing('courses', ['id' => $f['course']->id]);
    }

    #[DataProvider('databaseFailures')]
    public function test_failed_deletion_preserves_both_images_and_the_course(bool $throw): void
    {
        $f = $this->fixture();
        Log::spy();
        Course::deleting(function () use ($throw) {
            if ($throw) {
                throw new RuntimeException('Test-only deletion failure.');
            }

            return false;
        });
        try {
            $this->actingAs($f['owner'])->deleteJson('/api/v1/courses/'.$f['course']->id)->assertStatus(500);
        } finally {
            Course::flushEventListeners();
        }
        $this->assertDatabaseHas('courses', ['id' => $f['course']->id, 'banner_path' => $f['course']->banner_path]);
        Storage::disk('local')->assertExists([$f['course']->cover_path, $f['course']->banner_path]);
        Log::shouldHaveReceived('error')->once();
    }

    public static function databaseFailures(): array
    {
        return [[true], [false]];
    }

    public function test_cleanup_failure_does_not_falsely_fail_a_committed_deletion_or_skip_other_images(): void
    {
        $f = $this->fixture();
        $disk = Storage::disk('local');
        Log::spy();
        Storage::shouldReceive('disk')->once()->with('local')->andThrow(new RuntimeException('Test-only cover cleanup failure.'));
        Storage::shouldReceive('disk')->once()->with('local')->andReturn($disk);
        $this->actingAs($f['owner'])->deleteJson('/api/v1/courses/'.$f['course']->id)->assertNoContent();
        $this->assertTrue($disk->exists($f['course']->cover_path));
        $this->assertFalse($disk->exists($f['course']->banner_path));
        $this->assertDatabaseMissing('courses', ['id' => $f['course']->id]);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_missing_banner_files_and_courses_return_404(): void
    {
        $f = $this->fixture('published');
        Storage::disk('local')->delete($f['course']->banner_path);
        $this->getJson($this->bannerUrl($f['course']))->assertNotFound();
        $this->head($this->bannerUrl($f['course']))->assertNotFound()->assertContent('');
        $this->getJson('/api/v1/courses/999999/banner')->assertNotFound();
    }

    #[DataProvider('roundedBannerDimensions')]
    public function test_banner_ratio_allows_small_rounding_but_rejects_larger_deviations(int $width, int $height, bool $accepted): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner']);
        $created = $this->post('/api/v1/courses', [...$f['details'], 'banner' => $this->image($width, $height)], ['Accept' => 'application/json']);
        $updated = $this->post('/api/v1/courses/'.$f['course']->id, ['_method' => 'PATCH', 'banner' => $this->image($width, $height)], ['Accept' => 'application/json']);

        if ($accepted) {
            $created->assertCreated();
            $updated->assertOk();
            $current = $f['course']->fresh();
            $this->assertSame($this->png($width, $height), Storage::disk('local')->get($current->banner_path));
            $this->assertSame($f['course']->cover_path, $current->cover_path);
        } else {
            $created->assertUnprocessable()->assertJsonValidationErrors('banner');
            $updated->assertUnprocessable()->assertJsonValidationErrors('banner');
            $this->assertStringContainsString('0,5 %', $updated->json('errors.banner.0'));
            $this->assertSame($f['course']->banner_path, $f['course']->fresh()->banner_path);
            $this->assertDatabaseCount('courses', 1);
            $this->assertCount(2, Storage::disk('local')->allFiles());
        }
    }

    public static function roundedBannerDimensions(): array
    {
        return [
            'CS images' => [1916, 821, true],
            'Tarkov images' => [1914, 822, true],
            'near lower bound' => [2100, 904, true],
            'near upper bound' => [2100, 896, true],
            'outside lower bound' => [2100, 905, false],
            'outside upper bound' => [2100, 895, false],
        ];
    }

    public function test_banner_migration_preserves_existing_cover_and_course_data(): void
    {
        $f = $this->fixture();
        $migration = require database_path('migrations/2026_11_27_000001_add_banner_path_to_courses_table.php');
        $migration->down();
        $this->assertDatabaseHas('courses', ['id' => $f['course']->id, 'cover_path' => $f['course']->cover_path, 'title' => 'Banner course']);
        $migration->up();
        $this->assertDatabaseHas('courses', ['id' => $f['course']->id, 'cover_path' => $f['course']->cover_path, 'banner_path' => null]);
    }
}
