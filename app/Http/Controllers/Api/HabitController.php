<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Habit;
use App\Models\HabitLog;
use Carbon\Carbon;
use Illuminate\Http\Request;

class HabitController extends Controller
{
    public function index()
    {
        $today = Carbon::today()->toDateString();
        $habits = Habit::query()->where('user_id', auth()->id())->where('is_active', true)->orderBy('id')->get();

        // One query for every habit's completed days instead of two per habit.
        $logs = HabitLog::whereIn('habit_id', $habits->pluck('id'))->where('completed', true)
            ->get(['habit_id', 'log_date'])->groupBy('habit_id');

        return $this->successResponse($habits->map(function (Habit $habit) use ($logs, $today) {
            $dates = ($logs[$habit->id] ?? collect())->map(fn ($log) => $log->log_date->toDateString())->flip();

            return [...$habit->toArray(), 'done_today' => $dates->has($today), 'streak' => $this->streak($dates)];
        })->values());
    }

    public function store(Request $r)
    {
        return $this->successResponse(Habit::create([...$this->data($r), 'user_id' => auth()->id()]), 'Habit saved.', 201);
    }

    public function update(Request $r, int $id)
    {
        $habit = Habit::where('user_id', auth()->id())->findOrFail($id);
        $habit->update($this->data($r, false));

        return $this->successResponse($habit, 'Habit updated.');
    }

    public function destroy(int $id)
    {
        Habit::where('user_id', auth()->id())->findOrFail($id)->delete();

        return $this->successResponse([], 'Habit deleted.');
    }

    public function logToday(Request $r, int $id)
    {
        $habit = Habit::where('user_id', auth()->id())->findOrFail($id);
        $input = $r->validate([
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'completed' => ['sometimes', 'boolean'],
        ]);
        $date = $input['date'] ?? Carbon::today()->toDateString();
        $completed = (bool) ($input['completed'] ?? true);

        HabitLog::updateOrCreate(
            ['habit_id' => $habit->id, 'log_date' => $date],
            ['user_id' => auth()->id(), 'completed' => $completed]
        );

        $dates = HabitLog::where('habit_id', $habit->id)->where('completed', true)
            ->pluck('log_date')->map(fn ($d) => $d->toDateString())->flip();

        // done_today always describes today, even when a past date was logged.
        return $this->successResponse(['done_today' => $dates->has(Carbon::today()->toDateString()), 'streak' => $this->streak($dates)], 'Habit log saved.');
    }

    /** @param \Illuminate\Support\Collection<string, int> $loggedDates completed dates as keys */
    private function streak($loggedDates): int
    {
        $cursor = Carbon::today();
        if (! $loggedDates->has($cursor->toDateString())) {
            // Today not logged yet; still count an unbroken streak ending yesterday.
            $cursor->subDay();
        }

        $streak = 0;
        while ($loggedDates->has($cursor->toDateString())) {
            $streak++;
            $cursor->subDay();
        }

        return $streak;
    }

    private function data(Request $r, bool $required = true): array
    {
        return $r->validate([
            'name' => [$required ? 'required' : 'sometimes', 'string', 'max:160'],
            'frequency' => ['sometimes', 'in:daily,weekly'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
