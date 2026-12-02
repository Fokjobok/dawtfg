<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListCourseOutlineRequest;
use App\Http\Requests\StoreLessonRequest;
use App\Http\Resources\LessonResource;
use App\Models\Course;
use App\Models\CourseTopic;
use App\Models\CourseUnit;
use App\Models\Lesson;
use App\Models\LessonImage;
use App\Services\LessonCreationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LessonController extends Controller
{
    public function index(ListCourseOutlineRequest $request, Course $course, CourseTopic $topic, CourseUnit $unit): JsonResponse
    {
        $input = $request->validated();

        return LessonResource::collection($unit->lessons()->with(['author:id,name', 'images', 'unit.topic'])->orderBy('position')->orderBy('id')
            ->paginate($input['per_page'] ?? 20)->withQueryString())
            ->additional(['context' => [
                'course' => ['id' => $course->id, 'title' => $course->title],
                'topic' => ['id' => $topic->id, 'title' => $topic->title],
                'unit' => ['id' => $unit->id, 'title' => $unit->title],
                'can_create' => $request->user('web')->can('update', $course),
            ]])->response()->header('Cache-Control', 'no-store, private');
    }

    public function store(StoreLessonRequest $request, Course $course, CourseTopic $topic, CourseUnit $unit, LessonCreationService $lessons): JsonResponse
    {
        return (new LessonResource($lessons->create($request->user('web'), $course, $topic, $unit, $request->validated())))
            ->response()->setStatusCode(201)->header('Cache-Control', 'no-store, private');
    }

    public function image(Request $request, Course $course, CourseTopic $topic, CourseUnit $unit, Lesson $lesson, LessonImage $image): StreamedResponse
    {
        abort_unless($request->user('web')?->can('viewClassroom', $course), 404);
        abort_unless(Storage::disk('local')->exists($image->path), 404);

        return Storage::disk('local')->response($image->path, null, [
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], 'inline');
    }
}
