<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Contracts\AiAnalysisProvider;
use Carbon\Carbon;
use App\Http\Middleware\EnsureMenuManager;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LifeAssistantService
{
    /** type => [endpoint on this API, HTTP method, payload keys the endpoint accepts] */
    private const TARGETS = [
        'task' => ['/tasks', 'POST', ['title', 'notes', 'due_date', 'priority']],
        'habit' => ['/habits', 'POST', ['name', 'frequency']],
        'expense' => ['/transactions/expense', 'POST', ['account_id', 'category_id', 'amount', 'note', 'transaction_date']],
        'income' => ['/transactions/income', 'POST', ['account_id', 'category_id', 'amount', 'note', 'transaction_date']],
        'budget' => ['/budgets', 'POST', ['category_id', 'period_type', 'amount', 'carry_forward']],
        'recurring' => ['/recurring-expenses', 'POST', ['account_id', 'category_id', 'title', 'amount', 'frequency', 'start_date', 'note']],
        'transfer' => ['/transfers', 'POST', ['from_account_id', 'to_account_id', 'amount', 'note', 'transfer_date']],
        'folder' => ['/file-manager/folders', 'POST', ['name', 'parent_id']],
        'portfolio' => ['/portfolio-profile', 'PUT', ['name', 'headline', 'tagline', 'bio', 'location', 'email', 'phone', 'availability_status', 'availability_text', 'years_of_experience']],
    ];

    /** Portfolio fields quick add may change, with the validation rule each must pass. */
    private const PORTFOLIO_FIELDS = [
        'headline' => 'string|max:191', 'tagline' => 'string|max:255', 'bio' => 'string', 'location' => 'string|max:191',
        'email' => 'email|max:191', 'phone' => 'string|max:50', 'availability_status' => 'in:available,limited,unavailable',
        'availability_text' => 'string|max:191', 'years_of_experience' => 'integer|min:0',
    ];

    /** The model's date, only if it is a real YYYY-MM-DD; anything else is treated as not given. */
    private function validDate(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $date = Carbon::createFromFormat('Y-m-d', $value);

        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }

    // Provider (OpenAI or Claude) is chosen by REPORT_AI_PROVIDER, same as the financial reports.
    public function __construct(private readonly AiAnalysisProvider $ai) {}

    /** @param array<string, mixed> $briefing  data from DailyBriefingController */
    public function summarize(array $briefing): string
    {
        // Only names, dates and amounts are sent; never document numbers or notes.
        $briefing += ['date' => Carbon::today()->toDateString(), 'tasks_due' => [], 'habits' => [], 'bills_due_soon' => [], 'documents_expiring' => [], 'budgets_at_risk' => []];
        $facts = [
            'date' => $briefing['date'],
            'tasks_due_or_overdue' => collect($briefing['tasks_due'])->map(fn ($t) => ['title' => $t['title'], 'due' => $t['due_date'], 'priority' => $t['priority']]),
            'habits_today' => collect($briefing['habits'])->map(fn ($h) => ['name' => $h['name'], 'done' => $h['done_today']]),
            'bills_overdue_or_due_within_7_days' => collect($briefing['bills_due_soon'])->map(fn ($b) => ['name' => $b['name'], 'amount' => $b['amount'], 'due' => $b['due_date']]),
            'documents_expired_or_expiring_within_30_days' => collect($briefing['documents_expiring'])->map(fn ($d) => ['name' => $d['name'], 'expires' => $d['expiry_date']]),
            'budgets_at_risk' => collect($briefing['budgets_at_risk'])->map(fn ($b) => ['category' => $b['category_name'] ?? null, 'percent_used' => $b['progress_percent'] ?? null]),
        ];

        $result = $this->ai->complete(
            'You are a calm personal assistant. Write a short plain-text plan for the day (max 90 words) from the JSON facts. '
            .'Lead with the most urgent item, mention overdue or due-today work first, and use no markdown. If nothing is pending, say so in one sentence. Use only the given facts.',
            json_encode($facts, JSON_THROW_ON_ERROR),
            ['type' => 'object', 'additionalProperties' => false, 'properties' => ['summary' => ['type' => 'string']], 'required' => ['summary']],
            'daily_summary',
            400,
        );

        return trim((string) ($result['summary'] ?? ''));
    }

    /**
     * Turn free text into not-yet-saved proposals (one per item mentioned).
     *
     * @return array{items: list<array<string, mixed>>, accounts: mixed}
     */
    public function parseQuickAdd(string $text, int $userId): array
    {
        $accounts = Account::where('user_id', $userId)->where('is_active', true)->get(['id', 'name']);
        $categories = Category::where('user_id', $userId)->get(['id', 'name', 'type']);
        $today = Carbon::today();
        $nullable = fn (string $type, array $extra = []) => ['type' => [$type, 'null'], ...$extra];

        $result = $this->ai->complete(
            "Convert the user's message into a list of items (one per task, habit, expense, income, budget, recurring, transfer, folder or portfolio change mentioned, max 20). Today is {$today->toDateString()} ({$today->format('l')}). "
            .'type: task (to-do or reminder), habit (recurring routine), expense (money spent), income (money received), budget (set or change the spending limit of a category, e.g. "update budget to 5000 for food" or "food budget 3000 weekly"; NOT an expense), recurring (an expense that repeats on a schedule, e.g. "pay rent 15000 monthly"; frequency daily/weekly/monthly/yearly), transfer (money moved between two of the user\'s accounts: account_id is the source, to_account_id the destination), folder (create a new file-manager folder named in title), portfolio (change ONE public portfolio setting: setting_field and setting_value, e.g. "set my headline to Full-stack developer" or "availability limited"), or unknown if unclear. '
            .'Resolve relative dates to YYYY-MM-DD. For expense/income, pick category_id ONLY from the provided list matching by name (an item like "Food 1090" means category Food, amount 1090; "Office to Home 80" is a Transport expense); '
            .'account_id (and to_account_id for transfers): match the account the user names, including initials, abbreviations and spacing variants (e.g. "handcash" for "Hand Cash"; prefer an exact name match), else null. '
            .'An account named after a group of items ("A 100, B 50 from cash") applies to every preceding item that has no account of its own. amount is a plain number. title is a short note. Leave unused fields null.',
            json_encode(['message' => $text, 'accounts' => $accounts, 'categories' => $categories], JSON_THROW_ON_ERROR),
            [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => ['items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'type' => ['type' => 'string', 'enum' => ['task', 'habit', 'expense', 'income', 'budget', 'recurring', 'transfer', 'folder', 'portfolio', 'unknown']],
                            'title' => $nullable('string'),
                            'notes' => $nullable('string'),
                            'due_date' => $nullable('string'),
                            'priority' => $nullable('string', ['enum' => ['low', 'medium', 'high', null]]),
                            'frequency' => $nullable('string', ['enum' => ['daily', 'weekly', 'monthly', 'yearly', null]]),
                            'amount' => $nullable('number'),
                            'account_id' => $nullable('integer'),
                            'to_account_id' => $nullable('integer'),
                            'category_id' => $nullable('integer'),
                            'transaction_date' => $nullable('string'),
                            'period_type' => $nullable('string', ['enum' => ['weekly', 'monthly', null]]),
                            'setting_field' => $nullable('string', ['enum' => [...array_keys(self::PORTFOLIO_FIELDS), null]]),
                            'setting_value' => $nullable('string'),
                        ],
                        // OpenAI strict mode needs every property listed as required (nullable ones may be null).
                        'required' => ['type', 'title', 'notes', 'due_date', 'priority', 'frequency', 'amount', 'account_id', 'to_account_id', 'category_id', 'transaction_date', 'period_type', 'setting_field', 'setting_value'],
                    ],
                ]],
                'required' => ['items'],
            ],
            'quick_add',
            1200,
        );

        $canEditPortfolio = EnsureMenuManager::allows(User::find($userId));
        $items = [];
        $blockedPortfolio = false;
        foreach (array_slice($result['items'] ?? [], 0, 20) as $item) {
            if (($item['type'] ?? null) === 'portfolio' && ! $canEditPortfolio) {
                $blockedPortfolio = true;
                continue;
            }
            if ($proposal = $this->proposal($item, $accounts, $categories, $today, $userId)) {
                $items[] = $proposal;
            }
        }

        if ($items === [] && $blockedPortfolio) {
            throw new \DomainException('Only the site owner can change portfolio settings.');
        }
        if ($items === []) {
            throw new \DomainException('I could not understand that. Try something like "pay rent on the 5th" or "Food 250, Transport 80".');
        }

        return ['items' => $items, 'accounts' => $accounts];
    }

    private function proposal(array $item, $accounts, $categories, Carbon $today, int $userId): ?array
    {
        $type = $item['type'] ?? 'unknown';
        if (! isset(self::TARGETS[$type])) {
            return null;
        }

        // Every ID from the model is checked against this user's own rows before it can reach a write endpoint.
        $account = fn ($id) => $accounts->firstWhere('id', $id)?->id; // null: the user picks it in the preview
        $expenseCategory = $categories->where('type', 'EXPENSE')->firstWhere('id', $item['category_id'] ?? null);
        $number = is_numeric($item['amount'] ?? null) && (float) $item['amount'] > 0 ? number_format((float) $item['amount'], 2, '.', '') : null;
        $amount = null;

        switch ($type) {
            case 'task':
                if (! filled($item['title'])) {
                    return null;
                }
                $payload = ['title' => $item['title'], 'notes' => $item['notes'], 'due_date' => $this->validDate($item['due_date'] ?? null), 'priority' => $item['priority'] ?? 'medium'];
                $title = $item['title'];
                $detail = ucfirst($payload['priority']).' priority';
                break;

            case 'habit':
                if (! filled($item['title'])) {
                    return null;
                }
                $frequency = in_array($item['frequency'], ['daily', 'weekly'], true) ? $item['frequency'] : 'daily';
                $payload = ['name' => $item['title'], 'frequency' => $frequency];
                $title = $item['title'];
                $detail = ucfirst($frequency).' habit';
                break;

            case 'budget':
                if (! $expenseCategory || ! $number) {
                    return null;
                }
                $period = $item['period_type'] ?? 'monthly';
                // POST /budgets upserts by category + period, and requires carry_forward, so keep the existing setting.
                $existing = Budget::where('user_id', $userId)->where('category_id', $expenseCategory->id)->where('period_type', $period)->first();
                $payload = ['category_id' => $expenseCategory->id, 'period_type' => $period, 'amount' => $number, 'carry_forward' => (bool) $existing?->carry_forward];
                $amount = $number;
                $title = "{$expenseCategory->name} budget";
                $detail = ucfirst($period).($existing ? ' · currently '.number_format((float) $existing->amount, 2) : ' · new budget');
                break;

            case 'recurring':
                if (! $expenseCategory || ! $number) {
                    return null;
                }
                $frequency = strtoupper(in_array($item['frequency'], ['daily', 'weekly', 'monthly', 'yearly'], true) ? $item['frequency'] : 'monthly');
                $payload = [
                    'account_id' => $account($item['account_id'] ?? null),
                    'category_id' => $expenseCategory->id,
                    'title' => $item['title'] ?: $expenseCategory->name,
                    'amount' => $number,
                    'frequency' => $frequency,
                    'start_date' => $this->validDate($item['transaction_date'] ?? null) ?? $today->toDateString(),
                    'note' => $item['notes'],
                ];
                $amount = $number;
                $title = $payload['title'];
                $detail = ucfirst(strtolower($frequency)).' · '.$expenseCategory->name;
                break;

            case 'transfer':
                $from = $account($item['account_id'] ?? null);
                $to = $account($item['to_account_id'] ?? null);
                if (! $number) {
                    return null;
                }
                $payload = [
                    'from_account_id' => $from,
                    'to_account_id' => $to === $from ? null : $to,
                    'amount' => $number,
                    'note' => $item['title'] ?? $item['notes'],
                    'transfer_date' => $this->validDate($item['transaction_date'] ?? null) ?? $today->toDateString(),
                ];
                $amount = $number;
                $title = 'Transfer';
                $detail = $payload['note'] ?: 'Between your accounts';
                break;

            case 'folder':
                $name = trim((string) ($item['title'] ?? ''));
                if ($name === '' || mb_strlen($name) > 255 || preg_match('#[/\\\\]#', $name)) {
                    return null;
                }
                $payload = ['name' => $name, 'parent_id' => null];
                $title = $name;
                $detail = 'New folder in the file manager root';
                break;

            case 'portfolio':
                $field = $item['setting_field'] ?? null;
                $value = isset($item['setting_value']) ? trim($item['setting_value']) : '';
                if (! isset(self::PORTFOLIO_FIELDS[$field]) || $value === '' || validator([$field => $value], [$field => self::PORTFOLIO_FIELDS[$field]])->fails()) {
                    return null;
                }
                $current = DB::table('portfolio_profiles')->orderBy('id')->first();
                // The endpoint requires name; resend the current one so only the chosen field changes.
                $payload = ['name' => $current->name ?? PortfolioProfileService::defaultContent()['name'], $field => $field === 'years_of_experience' ? (int) $value : $value];
                $label = ucfirst(str_replace('_', ' ', $field));
                $title = "Portfolio · {$label}";
                $detail = ($current->{$field} ?? null) ? "“{$current->{$field}}” → “{$value}”" : "Set to “{$value}”";
                break;

            default: // expense, income
                $category = $categories->where('type', strtoupper($type))->firstWhere('id', $item['category_id'] ?? null);
                if (! $number || ($type === 'expense' && ! $category)) {
                    return null;
                }
                $payload = [
                    'account_id' => $account($item['account_id'] ?? null),
                    'category_id' => $category?->id,
                    'amount' => $number,
                    'note' => $item['title'] ?? $item['notes'],
                    'transaction_date' => $this->validDate($item['transaction_date'] ?? null) ?? $today->toDateString(),
                ];
                $amount = $number;
                $title = $payload['note'] ?: ($category?->name ?? ucfirst($type));
                $detail = $category?->name ?? 'No category';
        }

        return [
            'type' => $type,
            'label' => ucfirst($type).': '.$title.($amount ? " {$amount}" : ''),
            'title' => $title,
            'detail' => $detail,
            'amount' => $amount,
            'endpoint' => self::TARGETS[$type][0],
            'method' => self::TARGETS[$type][1],
            'payload' => array_intersect_key($payload, array_flip(self::TARGETS[$type][2])),
        ];
    }
}
