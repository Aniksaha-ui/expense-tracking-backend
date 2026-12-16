<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Habit;
use App\Models\HabitLog;
use App\Models\Task;
use App\Models\VaultDocument;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DailyBriefingController extends Controller
{
    public function index()
    {
        return $this->successResponse($this->data());
    }

    /** The briefing as an array so other callers (the AI summary) do not have to go through a controller response. */
    public function data(): array
    {
        $userId = auth()->id();
        $today = Carbon::today();

        $tasks = Task::where('user_id', $userId)->where('status', 'pending')->whereNotNull('due_date')
            ->where('due_date', '<=', $today->toDateString())->orderBy('due_date')->get();

        $habits = Habit::where('user_id', $userId)->where('is_active', true)->get();
        $doneToday = HabitLog::whereIn('habit_id', $habits->pluck('id'))->where('log_date', $today->toDateString())
            ->where('completed', true)->pluck('habit_id')->flip();

        // Overdue unpaid bills and already-expired documents stay visible until dealt with, like overdue tasks.
        $billsDueSoon = Bill::where('user_id', $userId)->where('is_active', true)->whereNull('paid_at')
            ->whereDate('due_date', '<=', $today->copy()->addDays(7))->orderBy('due_date')->get();

        $documentsExpiring = VaultDocument::where('user_id', $userId)->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', $today->copy()->addDays(30))->orderBy('expiry_date')->get();

        // A fresh request: the briefing is always for today, whatever query string the caller sent.
        $budgets = json_decode(app(BudgetController::class)->index(Request::create('/budgets'))->getContent(), true);
        $atRiskBudgets = array_values(array_filter(
            $budgets['data']['budgets'] ?? [],
            fn ($b) => ($b['warning_level'] ?? 'on_track') !== 'on_track'
        ));

        return [
            'date' => $today->toDateString(),
            'tasks_due' => $tasks,
            'habits' => $habits->map(fn (Habit $h) => ['id' => $h->id, 'name' => $h->name, 'done_today' => $doneToday->has($h->id)])->values(),
            'bills_due_soon' => $billsDueSoon,
            'documents_expiring' => $documentsExpiring,
            'budgets_at_risk' => $atRiskBudgets,
        ];
    }
}
