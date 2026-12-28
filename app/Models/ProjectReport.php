<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

#[Fillable(['project_id', 'user_id', 'status', 'full_project'])]
class ProjectReport extends Model
{
    use HasUuids, Prunable;

    public function path(): string
    {
        return "project-reports/{$this->id}.csv";
    }

    public static function coversWholeProject(Project $project, User $user): bool
    {
        return $user->role === 'admin' || $user->id === $project->owner_id;
    }

    public function prunable(): Builder
    {
        return static::whereNull('project_id')->orWhereNull('user_id');
    }

    protected function pruning(): void
    {
        if (! Storage::disk('local')->delete($this->path())) {
            throw new RuntimeException('Cannot remove the orphaned project report.');
        }
    }
}
