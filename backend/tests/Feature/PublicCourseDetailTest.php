<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Course;
use App\Models\Medal;
use App\Models\Specialty;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PublicCourseDetailTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role = UserRole::Coach, array $attributes = []): User
    {
        $user = new User(['name' => 'Coach '.User::count(), 'email' => 'detail'.User::count().'@example.test', 'password' => 'Test-only-password-123']);
        $user->forceFill($attributes);
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function course(array $attributes = []): Course
    {
        $owner = $this->user();
        $specialty = Specialty::create(['name' => 'Specialty '.Specialty::count()]);
        $owner->specialties()->attach($specialty);
        $course = new Course;
        $course->forceFill([
            'title' => 'Public course', 'description' => "Complete description.\nSecond paragraph.",
            'coach_id' => $owner->id, 'specialty_id' => $specialty->id,
            'status' => 'published', 'price' => '0.00', ...$attributes,
        ])->save();

        return $course;
    }

    public function test_guest_reads_only_public_details_with_nullable_category_and_level(): void
    {
        $course = $this->course();
        $response = $this->getJson('/api/v1/catalog/courses/'.$course->id)->assertOk()
            ->assertExactJson(['data' => [
                'id' => $course->id, 'title' => $course->title, 'description' => $course->description,
                'level' => null, 'price' => '0.00', 'category' => null,
                'specialty' => ['id' => $course->specialty_id, 'name' => $course->specialty->name],
                'coach' => ['id' => $course->coach_id, 'name' => $course->coach->name, 'avatar_url' => null, 'medals' => []],
                'additional_coaches' => [], 'cover_url' => null, 'banner_url' => null,
            ]]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->head('/api/v1/catalog/courses/'.$course->id)->assertOk()->assertContent('');
        $this->getJson('/api/v1/courses')->assertOk()->assertJsonMissingPath('data.0.category')
            ->assertJsonMissingPath('data.0.additional_coaches');
    }

    public function test_detail_includes_category_cover_and_sorted_public_collaborators(): void
    {
        $course = $this->course(['price' => '19.90', 'level' => 'expert', 'cover_path' => 'courses/covers/detail.png']);
        $category = Category::create(['name' => 'Videojuegos']);
        $course->specialty->update(['category_id' => $category->id]);
        $z = $this->user(attributes: ['name' => 'Zeta', 'avatar_path' => 'profiles/avatars/z.png']);
        $a = $this->user(attributes: ['name' => 'Alfa', 'bio' => 'Private biography']);
        foreach ([$z, $a] as $coach) {
            $coach->specialties()->attach($course->specialty_id);
            $course->additionalCoaches()->attach($coach);
        }
        $response = $this->getJson('/api/v1/catalog/courses/'.$course->id)->assertOk()
            ->assertJsonPath('data.category', ['id' => $category->id, 'name' => 'Videojuegos'])
            ->assertJsonPath('data.price', '19.90')->assertJsonPath('data.level', 'expert')
            ->assertJsonPath('data.cover_url', '/api/v1/courses/'.$course->id.'/cover')
            ->assertJsonPath('data.additional_coaches.0.id', $a->id)
            ->assertJsonPath('data.additional_coaches.1.id', $z->id)
            ->assertJsonPath('data.additional_coaches.1.avatar_url', '/api/v1/profiles/'.$z->id.'/avatar?v='.substr(hash('sha256', $z->avatar_path), 0, 16));
        $this->assertSame(['id', 'name', 'avatar_url', 'medals'], array_keys($response->json('data.additional_coaches.0')));
        foreach ([$course->coach, $a, $z] as $coach) {
            $this->assertStringNotContainsString($coach->email, $response->getContent());
        }
        $response->assertJsonMissingPath('data.cover_path')->assertJsonMissingPath('data.status')
            ->assertJsonMissingPath('data.can_delete')->assertJsonMissingPath('data.coach.avatar_path')
            ->assertJsonMissingPath('data.additional_coaches.0.bio');
    }

    #[DataProvider('hiddenStates')]
    public function test_hidden_courses_return_404_for_visitors_and_every_role(string $state): void
    {
        $course = $this->course();
        match ($state) {
            'draft' => $course->forceFill(['status' => 'draft'])->save(),
            'missing_coach' => $course->forceFill(['coach_id' => null])->save(),
            'missing_specialty' => $course->forceFill(['specialty_id' => null])->save(),
            'invalid_role' => $course->coach->forceFill(['role' => UserRole::Student])->save(),
            'unassigned' => $course->coach->specialties()->detach(),
        };
        $path = '/api/v1/catalog/courses/'.$course->id.'?status=published&include=private';
        $this->getJson($path)->assertNotFound()->assertExactJson(['error' => 'Not Found', 'code' => 404]);
        $this->head($path)->assertNotFound()->assertContent('');
        foreach (UserRole::cases() as $role) {
            $this->actingAs($this->user($role), 'web')->getJson($path)->assertNotFound();
        }
    }

    public static function hiddenStates(): array
    {
        return [['draft'], ['missing_coach'], ['missing_specialty'], ['invalid_role'], ['unassigned']];
    }

    public function test_missing_or_invalid_identifiers_return_404_without_details(): void
    {
        foreach (['999999', '0', 'invalid', '-1', '1.5'] as $id) {
            $path = '/api/v1/catalog/courses/'.$id;
            $this->getJson($path)->assertNotFound()->assertJsonMissingPath('data');
            $this->head($path)->assertNotFound()->assertContent('');
        }
    }

    public function test_medals_follow_specialty_and_privacy_for_every_reader(): void
    {
        $course = $this->course();
        $other = Specialty::create(['name' => 'Another specialty']);
        $public = Medal::create(['name' => 'Relevant', 'specialty_id' => $course->specialty_id]);
        $unrelated = Medal::create(['name' => 'Unrelated', 'specialty_id' => $other->id]);
        $course->coach->medals()->attach([$public->id, $unrelated->id]);
        $collaborator = $this->user();
        $collaborator->specialties()->attach($course->specialty_id);
        $collaborator->medals()->attach([$public->id, $unrelated->id]);
        $course->additionalCoaches()->attach($collaborator);
        $path = '/api/v1/catalog/courses/'.$course->id;
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.coach.medals')
            ->assertJsonPath('data.coach.medals.0.id', $public->id)
            ->assertJsonCount(1, 'data.additional_coaches.0.medals');
        $course->coach->forceFill(['is_private' => true, 'avatar_path' => 'profiles/avatars/private.png'])->save();
        $collaborator->forceFill(['medals_is_private' => true])->save();
        foreach ([$course->coach, $collaborator, $this->user(UserRole::Administrator)] as $reader) {
            $this->actingAs($reader, 'web')->getJson($path)->assertOk()
                ->assertJsonMissingPath('data.coach.medals')->assertJsonMissingPath('data.additional_coaches.0.medals')
                ->assertJsonPath('data.coach.name', $course->coach->name)
                ->assertJsonPath('data.coach.avatar_url', '/api/v1/profiles/'.$course->coach_id.'/avatar?v='.substr(hash('sha256', 'profiles/avatars/private.png'), 0, 16));
        }
    }

    public function test_public_details_do_not_grant_private_management_or_enrollment_permissions(): void
    {
        $course = $this->course();
        $this->getJson('/api/v1/catalog/courses/'.$course->id)->assertOk();
        $this->getJson('/api/v1/courses/'.$course->id)->assertUnauthorized();
        $student = $this->user(UserRole::Student);
        $this->actingAs($student, 'web')->getJson('/api/v1/courses/'.$course->id)->assertForbidden();
        $this->getJson('/api/v1/catalog/courses/'.$course->id)->assertOk()->assertJsonMissingPath('data.enrollments');
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_owner_can_read_draft_privately_but_the_public_detail_still_hides_it(): void
    {
        $draft = $this->course(['status' => 'draft']);
        $this->actingAs($draft->coach, 'web')->getJson('/api/v1/courses/'.$draft->id)->assertOk();
        $this->getJson('/api/v1/catalog/courses/'.$draft->id)->assertNotFound();
    }

    public function test_stale_collaborators_are_not_advertised_as_current_coaches(): void
    {
        $course = $this->course();
        $unassigned = $this->user();
        $student = $this->user(UserRole::Student);
        $student->specialties()->attach($course->specialty_id);
        $course->additionalCoaches()->attach([$unassigned->id, $student->id]);
        $this->getJson('/api/v1/catalog/courses/'.$course->id)->assertOk()->assertJsonPath('data.additional_coaches', []);
    }
}
