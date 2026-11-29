<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

class PublicCourseDetailResource extends PublicCourseResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'category' => $this->specialty->category ? new CategoryResource($this->specialty->category) : null,
            'banner_url' => $this->banner_path ? route('api.v1.courses.banner', ['course' => $this->id], false).'?v='.substr(hash('sha256', $this->banner_path), 0, 16) : null,
            'additional_coaches' => $this->additionalCoaches
                ->map(fn ($coach) => new PublicCoachResource($coach, $this->specialty_id))->values(),
        ];
    }
}
