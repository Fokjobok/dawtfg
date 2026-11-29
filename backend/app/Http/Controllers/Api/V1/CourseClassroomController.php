<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Course;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourseClassroomController extends Controller
{
    public function __invoke(Request $request, Course $course): JsonResponse
    {
        $actor = $request->user('web');
        abort_unless($actor?->can('viewClassroom', $course), 404);

        return response()->json(['data' => [
            'id' => $course->id, 'title' => $course->title, 'status' => $course->status,
            'can_manage' => $actor->can('update', $course),
            'can_delete_outline' => $actor->can('delete', $course),
        ]])->header('Cache-Control', 'no-store, private');
    }
}
