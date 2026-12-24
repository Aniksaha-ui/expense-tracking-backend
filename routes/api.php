<?php

use App\Http\Controllers\Admin\Menu\MenuController as AdminMenuController;
use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AchievementController;
use App\Http\Controllers\Api\JiraWorkController;
use App\Http\Controllers\Api\PortfolioContactController;
use App\Http\Controllers\Api\PortfolioProfileController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillController;
use App\Http\Controllers\Api\BlogController;
use App\Http\Controllers\Api\BudgetController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CronReportDeliverySettingController;
use App\Http\Controllers\Api\CronReportJobController;
use App\Http\Controllers\Api\DailyBriefingController;
use App\Http\Controllers\Api\DeveloperLogController;
use App\Http\Controllers\Api\ExperienceController;
use App\Http\Controllers\Api\FileManagerController;
use App\Http\Controllers\Api\FinancialAnomalyController;
use App\Http\Controllers\Api\FinancialIntelligenceController;
use App\Http\Controllers\Api\HabitController;
use App\Http\Controllers\Api\JiraAchievementController;
use App\Http\Controllers\Api\LifeAssistantController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProviderConfigurationController;
use App\Http\Controllers\Api\PublicationController;
use App\Http\Controllers\Api\PublicBlogController;
use App\Http\Controllers\Api\PublicPortfolioController;
use App\Http\Controllers\Api\RecurringExpenseController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TestimonialController;
use App\Http\Controllers\Api\TrainingController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\TransactionReceiptOcrController;
use App\Http\Controllers\Api\TransferController;
use App\Http\Controllers\Api\VaultDocumentController;
use App\Http\Middleware\EnsureDeveloper;
use App\Http\Middleware\EnsureMenuManager;
use App\Repository\Services\Menu\MenuPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Read-only portfolio feed & contact endpoint for the public portfolio website.
// Configure PORTFOLIO_BLOG_API_TOKEN and send it in the X-Portfolio-Token request header.
Route::prefix('public')->group(function () {
    Route::get('blogs', [PublicBlogController::class, 'index']);
    Route::get('blogs/categories', [PublicBlogController::class, 'categories']);
    Route::get('blogs/{blogId}', [PublicBlogController::class, 'show'])->whereNumber('blogId');
    Route::get('profile', [PublicPortfolioController::class, 'profile']);
    Route::get('home', [PublicPortfolioController::class, 'home']);
    Route::get('experiences', [PublicPortfolioController::class, 'experiences']);
    Route::get('projects', [PublicPortfolioController::class, 'projects']);
    Route::get('projects/{projectId}', [PublicPortfolioController::class, 'project'])->whereNumber('projectId');
    Route::get('publications', [PublicPortfolioController::class, 'publications']);
    Route::get('testimonials', [PublicPortfolioController::class, 'testimonials']);
    Route::get('trainings', [PublicPortfolioController::class, 'trainings']);
    Route::get('services', [PublicPortfolioController::class, 'services']);
    Route::get('achievements', [PublicPortfolioController::class, 'achievements']);
    Route::post('contact', [PublicPortfolioController::class, 'storeContact'])->middleware('throttle:5,1');
});

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');

    Route::middleware('auth:api')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('profile', [AuthController::class, 'profile']);
    });
});

Route::middleware(['auth:api', 'activity.notification'])->group(function () {
    Route::get('my-menu-items', function (Request $request, MenuPermissionService $permissions) {
        return response()->json(['isExecute' => 'success', 'data' => $permissions->forUser($request->user('api')), 'msg' => 'Menu items retrieved successfully']);
    });
    // Multipart form uploads cannot reliably be parsed on PUT requests by PHP.
    // Portfolio Profile (single row — no ID in URL)
    Route::get('portfolio-profile', [PortfolioProfileController::class, 'show']);
    Route::middleware(EnsureMenuManager::class)->group(function () {
        Route::put('portfolio-profile', [PortfolioProfileController::class, 'update']);
        Route::post('portfolio-profile/avatar', [PortfolioProfileController::class, 'uploadAvatar']);
        Route::delete('portfolio-profile/avatar', [PortfolioProfileController::class, 'destroyAvatar']);
        Route::post('portfolio-profile/resume', [PortfolioProfileController::class, 'uploadResume']);
        Route::delete('portfolio-profile/resume', [PortfolioProfileController::class, 'destroyResume']);
    });
    // Site-wide content, visitor messages and provider keys have no owner column, so only the site owner may use them.
    Route::middleware(EnsureMenuManager::class)->group(function () {
        Route::get('portfolio-contacts', [PortfolioContactController::class, 'index']);
        Route::get('portfolio-contacts/{contactId}', [PortfolioContactController::class, 'show'])->whereNumber('contactId');
        Route::put('portfolio-contacts/{contactId}', [PortfolioContactController::class, 'update'])->whereNumber('contactId');
        Route::delete('portfolio-contacts/{contactId}', [PortfolioContactController::class, 'destroy'])->whereNumber('contactId');
        Route::post('blogs/{blogId}', [BlogController::class, 'update']);
        Route::post('testimonials/{testimonialId}', [TestimonialController::class, 'update']);
        Route::post('trainings/{trainingId}', [TrainingController::class, 'update']);
        Route::apiResource('blogs', BlogController::class)->parameters(['blogs' => 'blogId']);
        Route::apiResource('experiences', ExperienceController::class)->parameters(['experiences' => 'experienceId']);
        Route::apiResource('projects', ProjectController::class)->parameters(['projects' => 'projectId']);
        Route::apiResource('publications', PublicationController::class)->parameters(['publications' => 'publicationId']);
        Route::apiResource('testimonials', TestimonialController::class)->parameters(['testimonials' => 'testimonialId']);
        Route::apiResource('trainings', TrainingController::class)->parameters(['trainings' => 'trainingId']);
        Route::apiResource('services', ServiceController::class)->parameters(['services' => 'serviceId']);
        // Keep the public API compatible with the existing `expriences` table spelling.
        Route::apiResource('expriences', ExperienceController::class)->parameters(['expriences' => 'experienceId']);
        Route::get('provider-configurations', [ProviderConfigurationController::class, 'index']);
        Route::put('provider-configurations', [ProviderConfigurationController::class, 'update']);
    });
    // Multipart form uploads cannot reliably be parsed on PUT requests by PHP.
    Route::post('achievements/{achievementId}', [AchievementController::class, 'update'])->whereNumber('achievementId');
    Route::get('bills', [BillController::class, 'index']);
    Route::post('bills', [BillController::class, 'store']);
    Route::put('bills/{id}', [BillController::class, 'update']);
    Route::delete('bills/{id}', [BillController::class, 'destroy']);
    Route::post('bills/{id}/paid', [BillController::class, 'markPaid']);
    Route::get('financial-anomalies', [FinancialAnomalyController::class, 'index']);
    Route::put('financial-anomalies/{id}/review', [FinancialAnomalyController::class, 'review']);
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::put('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::get('notification-preferences', [NotificationController::class, 'preferences']);
    Route::put('notification-preferences', [NotificationController::class, 'updatePreferences']);
    Route::put('notifications/{notificationId}/read', [NotificationController::class, 'markRead']);
    Route::delete('notifications/{notificationId}', [NotificationController::class, 'destroy']);
    Route::get('achievements', [AchievementController::class, 'index']);
    Route::get('achievements/stats', [AchievementController::class, 'stats']);
    Route::get('achievements/export', [AchievementController::class, 'export']);
    Route::post('achievements', [AchievementController::class, 'store']);
    Route::post('achievements/bulk', [AchievementController::class, 'storeBulk']);
    Route::get('jira-work/projects', [JiraWorkController::class, 'projects']);
    Route::post('jira-work/projects', [JiraWorkController::class, 'storeProject']);
    Route::put('jira-work/workspaces', [JiraWorkController::class, 'saveWorkspaces']);
    Route::post('jira-work/read-log', [JiraWorkController::class, 'readLog']);
    Route::post('jira-work/draft', [JiraWorkController::class, 'draft']);
    Route::get('jira-work/projects/{key}/issue-types', [JiraWorkController::class, 'issueTypes']);
    Route::get('jira-work/issues', [JiraWorkController::class, 'issues']);
    Route::post('jira-work/issues', [JiraWorkController::class, 'store']);
    Route::get('jira-work/issues/{key}', [JiraWorkController::class, 'show']);
    Route::put('jira-work/issues/{key}', [JiraWorkController::class, 'update']);
    Route::delete('jira-work/issues/{key}', [JiraWorkController::class, 'destroy']);
    Route::get('jira-work/issues/{key}/transitions', [JiraWorkController::class, 'transitions']);
    Route::post('jira-work/issues/{key}/transitions', [JiraWorkController::class, 'transition']);
    Route::get('jira-achievements', [JiraAchievementController::class, 'show']);
    Route::put('jira-achievements', [JiraAchievementController::class, 'save']);
    Route::post('jira-achievements/verify', [JiraAchievementController::class, 'verify']);
    Route::post('jira-achievements/sync-generate', [JiraAchievementController::class, 'syncAndGenerate']);
    Route::get('jira-achievements/generated', [JiraAchievementController::class, 'generatedIndex']);
    Route::put('jira-achievements/generated/{id}', [JiraAchievementController::class, 'updateGenerated']);
    Route::delete('jira-achievements/generated/{id}', [JiraAchievementController::class, 'deleteGenerated']);
    Route::post('jira-achievements/preview', [JiraAchievementController::class, 'preview']);
    Route::put('achievements/{achievementId}', [AchievementController::class, 'update']);
    Route::delete('achievements/{achievementId}', [AchievementController::class, 'destroy']);
    Route::get('budgets', [BudgetController::class, 'index']);
    Route::post('budgets', [BudgetController::class, 'store']);
    Route::put('budgets/{budgetId}', [BudgetController::class, 'update']);
    Route::delete('budgets/{budgetId}', [BudgetController::class, 'destroy']);
    Route::get('cron-report-delivery-settings', [CronReportDeliverySettingController::class, 'index']);
    Route::put('cron-report-delivery-settings', [CronReportDeliverySettingController::class, 'update']);
    Route::post('cron-report-jobs/{jobKey}/run', [CronReportJobController::class, 'run']);
    Route::apiResource('accounts', AccountController::class)->only(['index', 'store', 'show', 'update']);
    Route::get('categories', [CategoryController::class, 'index']);
    Route::post('categories', [CategoryController::class, 'store']);
    Route::put('categories/{categoryId}', [CategoryController::class, 'update']);
    Route::middleware(EnsureMenuManager::class)->group(function () {
        Route::get('admin/menu_items', [AdminMenuController::class, 'index']);
        Route::get('admin/menu_items/options', [AdminMenuController::class, 'options']);
        Route::get('admin/menu_items/users', [AdminMenuController::class, 'users']);
        Route::put('admin/menu_items/assign/user/{userId}', [AdminMenuController::class, 'syncUserMenus'])->whereNumber('userId');
        Route::put('admin/menu_items/assign/role', [AdminMenuController::class, 'syncRoleMenus']);
        Route::post('admin/menu_items', [AdminMenuController::class, 'store']);
        Route::get('admin/menu_items/{id}', [AdminMenuController::class, 'show'])->whereNumber('id');
        Route::post('admin/menu_items/update/{id}', [AdminMenuController::class, 'update'])->whereNumber('id');
        Route::put('admin/menu_items/{id}', [AdminMenuController::class, 'update'])->whereNumber('id');
        Route::delete('admin/menu_items/{id}', [AdminMenuController::class, 'destroy'])->whereNumber('id');
    });

    Route::prefix('transactions')->group(function () {
        Route::get('/', [TransactionController::class, 'index']);
        Route::post('income', [TransactionController::class, 'storeIncome']);
        Route::post('expense', [TransactionController::class, 'storeExpense']);
        Route::post('deposit', [TransactionController::class, 'storeDeposit']);
        Route::post('bulk', [TransactionController::class, 'storeBulk']);
        Route::post('scan-receipt', [TransactionReceiptOcrController::class, 'scan']);
        Route::put('{transactionId}', [TransactionController::class, 'update']);
        Route::patch('{transactionId}', [TransactionController::class, 'update']);
    });

    Route::prefix('transfers')->group(function () {
        Route::get('/', [TransferController::class, 'index']);
        Route::post('/', [TransferController::class, 'store']);
        Route::post('withdraw-to-cash', [TransferController::class, 'withdrawToCash']);
        Route::put('{transferId}', [TransferController::class, 'update']);
        Route::patch('{transferId}', [TransferController::class, 'update']);
    });

    Route::prefix('recurring-expenses')->group(function () {
        Route::get('/', [RecurringExpenseController::class, 'index']);
        Route::post('/', [RecurringExpenseController::class, 'store']);
        Route::put('{recurringExpenseId}', [RecurringExpenseController::class, 'update']);
        Route::post('{recurringExpenseId}/run', [RecurringExpenseController::class, 'run']);
        Route::post('run-due', [RecurringExpenseController::class, 'runDue']);
    });

    Route::prefix('reports')->group(function () {
        Route::get('financial-overview', [ReportController::class, 'financialOverview']);
        Route::get('summary', [ReportController::class, 'summary']);
        Route::get('account-balances', [ReportController::class, 'accountBalances']);
        Route::get('burn-rate-analysis', [ReportController::class, 'burnRateAnalysis']);
        Route::get('category-breakdown', [ReportController::class, 'categoryBreakdown']);
        Route::get('category-weekly-analysis', [ReportController::class, 'categoryWeeklyAnalysis']);
        Route::get('category-usage-analysis', [ReportController::class, 'categoryUsageAnalysis']);
        Route::get('daywise-expenses', [ReportController::class, 'daywiseExpenses']);
        Route::get('cash-flow', [ReportController::class, 'cashFlow']);
        Route::get('weekly-current-month-analysis', [ReportController::class, 'currentMonthWeeklyExpenseAnalysis']);
        Route::get('current-vs-previous-month-analysis', [ReportController::class, 'currentVsPreviousMonthAnalysis']);
        Route::get('due-recurring', [ReportController::class, 'dueRecurring']);
    });

    Route::prefix('financial-intelligence')->group(function () {
        Route::get('dashboard', [FinancialIntelligenceController::class, 'dashboard']);
        Route::get('forecast', [FinancialIntelligenceController::class, 'forecast']);
        Route::get('monthly-week-comparison', [FinancialIntelligenceController::class, 'monthlyWeekComparison']);
        Route::post('ask', [FinancialIntelligenceController::class, 'ask']);
        Route::get('goals', [FinancialIntelligenceController::class, 'goals']);
        Route::post('goals', [FinancialIntelligenceController::class, 'storeGoal']);
        Route::put('goals/{goalId}', [FinancialIntelligenceController::class, 'updateGoal']);
        Route::delete('goals/{goalId}', [FinancialIntelligenceController::class, 'destroyGoal']);
    });

    Route::prefix('file-manager')->group(function () {
        Route::get('items', [FileManagerController::class, 'index']);
        Route::post('folders', [FileManagerController::class, 'storeFolder']);
        Route::patch('folders/{folderId}', [FileManagerController::class, 'renameFolder']);
        Route::delete('folders/{folderId}', [FileManagerController::class, 'destroyFolder']);
        Route::post('folders/{folderId}/delete', [FileManagerController::class, 'destroyFolder']);
        Route::post('files', [FileManagerController::class, 'uploadFiles']);
        Route::get('files/{fileId}/versions', [FileManagerController::class, 'versions']);
        Route::post('files/{fileId}/versions', [FileManagerController::class, 'uploadVersion']);
        Route::post('files/{fileId}/versions/{versionId}/restore', [FileManagerController::class, 'restoreVersion']);
        Route::get('files/{fileId}/preview', [FileManagerController::class, 'previewFile']);
        Route::get('files/{fileId}/content', [FileManagerController::class, 'textContent']);
        Route::post('files/{fileId}/content', [FileManagerController::class, 'updateTextContent']);
        Route::get('files/{fileId}/download', [FileManagerController::class, 'downloadFile']);
        Route::post('files/download', [FileManagerController::class, 'downloadFiles']);
        Route::patch('files/{fileId}', [FileManagerController::class, 'renameFile']);
        Route::delete('files/{fileId}', [FileManagerController::class, 'destroyFile']);
        Route::post('files/{fileId}/delete', [FileManagerController::class, 'destroyFile']);
    });

    Route::middleware(EnsureDeveloper::class)->group(function () {
        Route::get('developer-logs', [DeveloperLogController::class, 'index']);
        Route::get('developer-logs/{logId}', [DeveloperLogController::class, 'show'])->whereNumber('logId');
    });

    Route::get('daily-briefing', [DailyBriefingController::class, 'index']);
    Route::post('life-assistant/summary', [LifeAssistantController::class, 'summary']);
    Route::post('life-assistant/quick-add', [LifeAssistantController::class, 'quickAdd']);

    Route::prefix('tasks')->group(function () {
        Route::get('/', [TaskController::class, 'index']);
        Route::post('/', [TaskController::class, 'store']);
        Route::put('{taskId}', [TaskController::class, 'update']);
        Route::post('{taskId}/toggle', [TaskController::class, 'toggle']);
        Route::delete('{taskId}', [TaskController::class, 'destroy']);
    });

    Route::prefix('habits')->group(function () {
        Route::get('/', [HabitController::class, 'index']);
        Route::post('/', [HabitController::class, 'store']);
        Route::put('{habitId}', [HabitController::class, 'update']);
        Route::post('{habitId}/log', [HabitController::class, 'logToday']);
        Route::delete('{habitId}', [HabitController::class, 'destroy']);
    });

    Route::prefix('vault-documents')->group(function () {
        Route::get('/', [VaultDocumentController::class, 'index']);
        Route::post('/', [VaultDocumentController::class, 'store']);
        Route::put('{documentId}', [VaultDocumentController::class, 'update']);
        Route::delete('{documentId}', [VaultDocumentController::class, 'destroy']);
    });
});
