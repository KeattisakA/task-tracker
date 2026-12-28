<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Table('tasks')]
#[Fillable(['project_id', 'assignee_id', 'title', 'description', 'status', 'due_date'])]
class Task extends Model
{
    protected function casts(): array
    {
        return ['due_date' => 'date:Y-m-d'];
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->role === 'admin') {
            return $query;
        }

        return $query->where(fn (Builder $tasks) => $tasks
            ->where('assignee_id', $user->id)
            ->orWhereHas('project', fn (Builder $project) => $project->where('owner_id', $user->id))
        );
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function comments()
    {
        return $this->hasMany(Comment::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class)->chaperone('task');
    }
}
