<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'project_id'  => ['required', 'exists:projects,id'],
            'title'       => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'status'      => ['sometimes', 'in:todo,doing,done'],
            'due_date'    => ['nullable', 'date', 'after_or_equal:today'],
            'assignee_id' => ['sometimes', 'nullable', 'exists:users,id'],
        ];
    }
}