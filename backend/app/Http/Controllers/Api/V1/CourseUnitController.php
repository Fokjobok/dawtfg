<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListCourseOutlineRequest;
use App\Http\Requests\StoreCourseOutlineRequest;
use App\Http\Requests\UpdateCourseOutlineRequest;
use App\Http\Resources\CourseUnitResource;
use App\Models\Course;
use App\Models\CourseTopic;
use App\Models\CourseUnit;
use App\Services\CourseOutlineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CourseUnitController extends Controller
{
    public function index(ListCourseOutlineRequest $request, Course $course, CourseTopic $topic): JsonResponse
    {
        $input = $request->validated();

        return CourseUnitResource::collection($topic->units()->withCount('lessons')->orderBy('position')->orderBy('id')
            ->paginate($input['per_page'] ?? 20)->withQueryString())->response()->header('Cache-Control', 'no-store, private');
    }

    public function store(StoreCourseOutlineRequest $request, Course $course, CourseTopic $topic, CourseOutlineService $outline): JsonResponse
    {
        return (new CourseUnitResource($outline->createUnit($request->user('web'), $course, $topic, $request->validated())))
            ->response()->setStatusCode(201)->header('Cache-Control', 'no-store, private');
    }

    public function update(UpdateCourseOutlineRequest $request, Course $course, CourseTopic $topic, CourseUnit $unit, CourseOutlineService $outline): JsonResponse
    {
        return (new CourseUnitResource($outline->updateUnit($request->user('web'), $course, $topic, $unit, $request->validated())))
            ->response()->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Request $request, Course $course, CourseTopic $topic, CourseUnit $unit, CourseOutlineService $outline): Response
    {
        $outline->deleteUnit($request->user('web'), $course, $topic, $unit);

        return response()->noContent()->header('Cache-Control', 'no-store, private');
    }
}
