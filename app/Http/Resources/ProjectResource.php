<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'tasks_count' => $this->whenCounted('tasks'),
            'done_tasks_count' => $this->whenHas('done_tasks_count'),
            'owner' => new UserResource($this->whenLoaded('owner')),
            'create_at' => $this->create_at,
        ];
    }
}
