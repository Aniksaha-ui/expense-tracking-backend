# Expense Tracker API (Backend)

Laravel REST API behind the **Life Dashboard** web app (companion repo: `Aniksaha-ui/Life-Dashboard`, React + TypeScript). It covers personal finance (accounts, ledger, budgets, reports, AI insights), daily life tools (tasks, habits, document vault, daily briefing) and the content backend for a public portfolio site.

## Contents

- [Features](#features)
- [Tech stack](#tech-stack)
- [Getting started](#getting-started)
- [Configuration](#configuration)
- [Architecture](#architecture)
- [API overview](#api-overview)
- [Scheduled jobs](#scheduled-jobs)
- [Testing](#testing)
- [Scheduled category-wise expense email](#scheduled-category-wise-expense-email)
- [Disable Savings Offers PDFs and Google searches](#disable-savings-offers-pdfs-and-google-searches)

## Features

**Money**
- Accounts of type `CARD`, `BANK`, `CASH`, `MOBILE_BANKING` with a running balance.
- Ledger with transaction types `OPENING_BALANCE`, `INCOME`, `EXPENSE`, `WITHDRAW`, `DEPOSIT`, `TRANSFER`, `RECURRING`. Single and bulk entry, edit, history is never deleted.
- Transfers between accounts and withdraw-to-cash.
- Recurring expenses (`DAILY`, `WEEKLY`, `MONTHLY`, `YEARLY`), run one or all due.
- Budgets with warning / exceeded levels, bills with paid tracking, financial anomaly detection and review.
- Receipt OCR (Google Cloud Vision, optional OpenAI Vision fallback) to prefill an expense from a photo.

**Reports and intelligence**
- Reports: financial overview, summary, account balances, burn rate, category breakdown, weekly category analysis, day-wise expenses, cash flow, current vs previous month, due recurring.
- Financial Intelligence: dashboard, forecast with scenarios, savings goals, month/week comparison, and a natural-language "ask" endpoint.
- AI analysis provider is swappable between OpenAI and Claude via `REPORT_AI_PROVIDER`.
- PDF (Dompdf) and Excel (FastExcel) export; scheduled PDF emails (see [Scheduled jobs](#scheduled-jobs)).

**Life tools**
- Tasks, habits with streaks, vault documents with expiry, aggregated **daily briefing**.
- Life Assistant: AI summary of the briefing and natural-language **quick add** (parses free text into proposed tasks/expenses for the user to confirm).
- File Manager: folders, uploads, versions and restore, previews, text editing, multi-file download.
- In-app notification centre with per-user preferences; Telegram messages; optional Jira integration that turns issues into achievements.

**Portfolio CMS**
- Blogs, experiences, projects, publications, testimonials, trainings, services, achievements, portfolio profile (avatar, resume), contact messages.
- Public read-only `/api/public/*` feed for the portfolio website, protected by a shared token header.

**Access control**
- JWT login/logout/profile; every row is scoped to `user_id`.
- Menu-based permissions: users and roles are assigned menu items, the frontend only shows and allows those routes. A manager (`MENU_MANAGER_EMAIL`) administers them.

## Tech stack

| Area | Choice |
| --- | --- |
| Language / framework | PHP 8.3, Laravel 13 |
| Database | MySQL (SQLite for tests) |
| Auth | Custom JWT service with token blacklist table |
| Queue / cache / sessions | Database drivers |
| PDF / Excel | `dompdf/dompdf`, `rap2hpoutre/fast-excel` |
| Google | `google/auth` (Vision OCR) |
| AI | OpenAI and Anthropic Claude behind one `AiAnalysisProvider` contract |
| Dev tooling | PHPUnit 12, Laravel Pint, Pail, Tinker |

## Getting started

Requirements: PHP 8.3+, Composer, MySQL, Node (only for the Vite assets).

```bash
composer install
cp .env.example .env
php artisan key:generate
# set DB_* and JWT_SECRET in .env, then:
php artisan migrate
php artisan serve          # http://localhost:8000, API at /api
```

`composer run setup` does the install, key, migrate and asset build in one go; `composer run dev` starts the server, queue listener, log tail and Vite together.

Public sign-up is off by default. To create a user, set `ALLOW_REGISTRATION=true`, call `POST /api/auth/register`, then set it back to `false` (run `php artisan config:cache` after each change if config is cached) and log in. The new user will see no pages until menu items are assigned (see [Architecture](#architecture)).

## Configuration

Copy `.env.example`; the important groups are:

| Group | Keys |
| --- | --- |
| Core | `APP_URL`, `DB_*`, `QUEUE_CONNECTION=database`, `CACHE_STORE=database` |
| Auth | `JWT_SECRET`, `JWT_TTL` (minutes, default 1440), `JWT_ISSUER` |
| Menu admin | `MENU_MANAGER_EMAIL`, `MENU_MANAGER_USER_ID` |
| Public portfolio | `PORTFOLIO_BLOG_API_TOKEN` (sent by the portfolio site as `X-Portfolio-Token`) |
| Mail | `MAIL_*` |
| Scheduled reports | `EXPENSE_REPORT_*`, `COST_REPORT_*`, `EXPENSE_INTELLIGENCE_*`, recipients, send times, timezone |
| OCR | `OCR_ENABLED`, `OCR_DRIVER`, `GOOGLE_CLOUD_PROJECT`, `GOOGLE_APPLICATION_CREDENTIALS`, `OCR_OPENAI_*` |
| AI analysis | `REPORT_AI_PROVIDER` (`openai` or `claude`), `OPENAI_REPORT_*`, `CLAUDE_REPORT_*` |
| Other | `SERPER_API_KEY`, `SAVINGS_OFFERS_ENABLED`, Telegram, `AWS_*`, `DOMPDF_*` |

Keep all provider credentials on the server. Never expose them to the browser.

## Architecture

```
app/
├── Http/Controllers/Api/   # thin controllers, one per resource
├── Http/Controllers/Admin/ # menu administration
├── Http/Middleware/        # AttachApiTraceId, RecordInAppActivity, EnsureMenuManager, EnsurePortfolioToken
├── Services/               # business logic (Transaction, Transfer, Report, FinancialIntelligence, LifeAssistant, FileManager, Jwt, ...)
├── Services/AiProviders/   # OpenAI and Claude implementations
├── Repository/Services/    # menu permission resolution
├── Models/                 # 32 Eloquent models
├── Enums/                  # AccountType, TransactionType, RecurringFrequency
├── Console/Commands/       # report emails, notification checks, credential checks
├── Mail/                   # report mailables
└── Support/                # ApiResponse, MoneyHelper, TraceId, PublicStorageUrl
routes/api.php  routes/console.php (scheduler)
database/migrations/        # 42 migrations
resources/views/            # PDF and mail templates
```

Rules the code follows:

- Controllers validate and delegate to a service; services own the logic and balance changes.
- Money is `decimal(12,2)` and handled as strings, never floats.
- Every balance change runs inside `DB::transaction()`, checks the balance first, and updates the account's current balance. Transaction history is never deleted.
- Every table has `user_id`; queries are always scoped to the authenticated user.
- Responses use a common envelope from `ApiResponse` (`isExecute`, `data`, `msg`) and carry a trace id header.
- Successful write requests create an in-app notification (`RecordInAppActivity`), de-duplicated by payload.
- A page is reachable only if a `menu_items` row is assigned to the user or their role. A new frontend page needs a migration or admin action that adds its menu item.

## API overview

All routes are under `/api`. Everything except `auth/register`, `auth/login` and `public/*` needs `Authorization: Bearer <jwt>`. See [routes/api.php](routes/api.php) for the full list.

| Prefix | Purpose |
| --- | --- |
| `auth/*` | register, login, logout, profile |
| `my-menu-items`, `admin/menu_items/*` | permissions and menu admin |
| `accounts`, `categories`, `transactions/*`, `transfers/*`, `recurring-expenses/*`, `budgets`, `bills`, `financial-anomalies` | money |
| `reports/*`, `financial-intelligence/*` | analysis |
| `daily-briefing`, `life-assistant/*`, `tasks`, `habits`, `vault-documents` | life tools |
| `file-manager/*` | files and folders |
| `notifications`, `notification-preferences` | notification centre |
| `blogs`, `experiences`, `projects`, `publications`, `testimonials`, `trainings`, `services`, `achievements`, `portfolio-profile`, `portfolio-contacts` | portfolio CMS |
| `cron-report-delivery-settings`, `cron-report-jobs/{key}/run`, `provider-configurations`, `jira-achievements/*` | integrations and job control |
| `developer-logs` | log viewer, only for `DEVELOPER_EMAILS` (or the menu manager when empty) |
| `public/*` | read-only portfolio feed plus rate-limited `contact` form (needs `X-Portfolio-Token`) |

Example:

```bash
curl -X POST http://localhost:8000/api/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"you@example.com","password":"secret"}'
```

## Scheduled jobs

Defined in [routes/console.php](routes/console.php); each can be disabled or retimed from `.env`.

| Command | Default schedule |
| --- | --- |
| `notifications:check` | hourly |
| `developer-logs:import` | every minute: stores new `storage/logs/*.log` entries in `developer_logs` |
| `model:prune --model=App\Models\DeveloperLog` | daily 03:00: deletes entries older than `DEVELOPER_LOG_RETENTION_DAYS` (14) |
| `expense-reports:email` | daily 08:00 |
| `cost-reduction-reports:email` | daily 08:30 |
| `financial-overview-reports:email` | daily 09:00 |
| `savings-offers-reports:email` | daily 10:00 |
| `expense-intelligence-reports:email` | daily 21:00, weekly, bi-weekly, monthly |

All run in `Asia/Dhaka` by default, without overlapping, on one server. They also need a queue worker (`php artisan queue:work`) and the scheduler running (see below).

## Testing

```bash
php artisan config:clear
php artisan test
```

[phpunit.xml](phpunit.xml) uses in-memory SQLite. Always run `config:clear` first: a cached config can make the tests hit the real database and wipe it. Feature tests cover auth, the expense flow, menu permissions, reports, financial intelligence, notifications, the life assistant and the life-dashboard endpoints.

## Scheduled category-wise expense email

The application sends PDF summaries of each user's current-month expenses to
`sahaanik1045@gmail.com`. Reports are grouped by category, run every day at
`08:00` in `Asia/Dhaka`, and skip users who had no expenses.

Configure the schedule in `.env`:

```env
EXPENSE_REPORT_ENABLED=true
EXPENSE_REPORT_SEND_TIME=08:00
EXPENSE_REPORT_TIMEZONE=Asia/Dhaka
EXPENSE_REPORT_SKIP_EMPTY=true
```

Run a report manually:

```shell
php artisan expense-reports:email --from=2026-06-01 --to=2026-06-30
```

Laravel's scheduler must be triggered once per minute in production.

## Disable Savings Offers PDFs and Google searches

Set the following in `.env` to prevent Savings Offers PDF generation, attachment,
and all Serper/Google offer searches:

```env
SAVINGS_OFFERS_ENABLED=false
```

Linux cron:

```cron
* * * * * cd /path/to/expense-tracking-backend && php artisan schedule:run >> /dev/null 2>&1
```

For local Windows/XAMPP development, run:

```powershell
php artisan schedule:work
```

For a persistent Windows deployment, create a Task Scheduler task that runs
`D:\xampp\php\php.exe artisan schedule:run` every minute with this project
directory as its "Start in" directory.

## License

MIT.
