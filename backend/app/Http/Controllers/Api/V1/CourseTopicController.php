<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListCourseOutlineRequest;
use App\Http\Requests\StoreCourseOutlineRequest;
use App\Http\Requests\UpdateCourseOutlineRequest;
use App\Http\Resources\CourseTopicResource;
use App\Models\Course;
use App\Models\CourseTopic;
use App\Services\CourseOutlineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CourseTopicController extends Controller
{
    public function index(ListCourseOutlineRequest $request, Course $course): JsonResponse
    {
        $input = $request->validated();

        return CourseTopicResource::collection($course->topics()->withCount('units')->orderBy('position')->orderBy('id')
            ->paginate($input['per_page'] ?? 20)->withQueryString())->response()->header('Cache-Control', 'no-store, private');
    }

    public function store(StoreCourseOutlineRequest $request, Course $course, CourseOutlineService $outline): JsonResponse
    {
        $topic = $outline->createTopic($request->user('web'), $course, $request->validated())->loadCount('units');

        return (new CourseTopicResource($topic))->response()->setStatusCode(201)->header('Cache-Control', 'no-store, private');
    }

    public function update(UpdateCourseOutlineRequest $request, Course $course, CourseTopic $topic, CourseOutlineService $outline): JsonResponse
    {
        return (new CourseTopicResource($outline->updateTopic($request->user('web'), $course, $topic, $request->validated())->loadCount('units')))
            ->response()->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Request $request, Course $course, CourseTopic $topic, CourseOutlineService $outline): Response
    {
        $outline->deleteTopic($request->user('web'), $course, $topic);

        return response()->noContent()->header('Cache-Control', 'no-store, private');
    }
}
