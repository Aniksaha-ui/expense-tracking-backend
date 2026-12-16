<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Task;
use Illuminate\Http\Request;

class TaskController extends Controller
{
    public function index(Request $r)
    {
        $query = Task::query()->where('user_id', auth()->id());
        if ($r->query('status') && $r->query('status') !== 'all') {
            $query->where('status', $r->query('status'));
        }

        return $this->successResponse($query->orderByRaw("due_date IS NULL, due_date")->orderBy('id', 'desc')->get());
    }

    public function store(Request $r)
    {
        return $this->successResponse(Task::create([...$this->data($r), 'user_id' => auth()->id()]), 'Task saved.', 201);
    }

    public function update(Request $r, int $id)
    {
        $task = Task::where('user_id', auth()->id())->findOrFail($id);
        $data = $this->data($r, false);
        if (isset($data['status']) && $data['status'] !== $task->status) {
            $data['completed_at'] = $data['status'] === 'done' ? now() : null;
        }
        $task->update($data);

        return $this->successResponse($task, 'Task updated.');
    }

    public function destroy(int $id)
    {
        Task::where('user_id', auth()->id())->findOrFail($id)->delete();

        return $this->successResponse([], 'Task deleted.');
    }

    public function toggle(int $id)
    {
        $task = Task::where('user_id', auth()->id())->findOrFail($id);
        $isDone = $task->status === 'done';
        $task->update(['status' => $isDone ? 'pending' : 'done', 'completed_at' => $isDone ? null : now()]);

        return $this->successResponse($task->fresh(), 'Task updated.');
    }

    private function data(Request $r, bool $required = true): array
    {
        return $r->validate([
            'title' => [$required ? 'required' : 'sometimes', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'due_date' => ['nullable', 'date'],
            'priority' => ['sometimes', 'in:low,medium,high'],
            'status' => ['sometimes', 'in:pending,done'],
        ]);
    }
}
