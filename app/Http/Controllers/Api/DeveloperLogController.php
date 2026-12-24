<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeveloperLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeveloperLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'level' => ['nullable', 'in:debug,info,notice,warning,error,critical,alert,emergency'],
            'search' => ['nullable', 'string', 'max:200'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $search = $data['search'] ?? null;

        return $this->successResponse(
            DeveloperLog::query()
                ->select(['id', 'logged_at', 'level', 'source', 'trace_id', 'message'])
                ->when($data['level'] ?? null, fn ($query, $level) => $query->where('level', $level))
                // INSTR instead of LIKE: log text is full of \, % and _.
                ->when($search, fn ($query) => $query->where(fn ($query) => $query
                    ->where('trace_id', $search)
                    ->orWhereRaw('INSTR(message, ?) > 0', [$search])
                    ->orWhereRaw('INSTR(details, ?) > 0', [$search])))
                ->orderByDesc('logged_at')->orderByDesc('id')
                ->paginate($data['per_page'] ?? 50)
        );
    }

    public function show(int $logId): JsonResponse
    {
        return $this->successResponse(DeveloperLog::findOrFail($logId));
    }
}
