<?php

namespace Tests\Feature\Api;

use App\Models\Bill;
use App\Models\Task;
use App\Models\User;
use App\Models\VaultDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LifeDashboardApiTest extends TestCase
{
    use RefreshDatabase;

    private function auth(): array
    {
        $token = $this->postJson('/api/auth/register', [
            'name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_validation_and_missing_records_use_the_api_envelope(): void
    {
        $h = $this->auth();

        $this->withHeaders($h)->postJson('/api/tasks', [])
            ->assertStatus(422)->assertJsonPath('isExecute', 'failed')->assertJsonStructure(['data', 'msg', 'errors' => ['title']]);

        $this->withHeaders($h)->putJson('/api/tasks/9999', ['title' => 'x'])
            ->assertStatus(404)->assertJsonPath('isExecute', 'failed')->assertJsonPath('msg', 'Record not found.');
    }

    public function test_updating_task_status_through_put_sets_and_clears_completed_at(): void
    {
        $h = $this->auth();
        $id = $this->withHeaders($h)->postJson('/api/tasks', ['title' => 'Pay rent'])->json('data.id');

        $this->withHeaders($h)->putJson("/api/tasks/$id", ['status' => 'done'])->assertOk();
        $this->assertNotNull(Task::find($id)->completed_at);

        $this->withHeaders($h)->putJson("/api/tasks/$id", ['status' => 'pending'])->assertOk();
        $this->assertNull(Task::find($id)->completed_at);
    }

    public function test_habit_log_rejects_bad_dates_and_reports_today_status(): void
    {
        $h = $this->auth();
        $id = $this->withHeaders($h)->postJson('/api/habits', ['name' => 'Read'])->json('data.id');

        $this->withHeaders($h)->postJson("/api/habits/$id/log?date=not-a-date")->assertStatus(422);
        $this->withHeaders($h)->postJson('/api/habits/'.$id.'/log?date='.Carbon::tomorrow()->toDateString())->assertStatus(422);

        // Logging yesterday must not claim today is done.
        $this->withHeaders($h)->postJson("/api/habits/$id/log?date=".Carbon::yesterday()->toDateString())
            ->assertOk()->assertJsonPath('data.done_today', false)->assertJsonPath('data.streak', 1);
        $this->withHeaders($h)->postJson("/api/habits/$id/log")->assertOk()->assertJsonPath('data.done_today', true)->assertJsonPath('data.streak', 2);

        $this->withHeaders($h)->getJson('/api/habits')->assertOk()
            ->assertJsonPath('data.0.done_today', true)->assertJsonPath('data.0.streak', 2);
    }

    public function test_vault_document_expiry_cannot_precede_issue_date(): void
    {
        $h = $this->auth();

        $this->withHeaders($h)->postJson('/api/vault-documents', ['name' => 'Passport', 'issued_date' => '2026-05-01', 'expiry_date' => '2026-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors('expiry_date');
        $this->withHeaders($h)->postJson('/api/vault-documents', ['name' => 'Passport', 'expiry_date' => '2026-01-01'])->assertCreated();
    }

    public function test_briefing_keeps_overdue_bills_and_expired_documents(): void
    {
        $h = $this->auth();
        $userId = User::first()->id;
        Bill::create(['user_id' => $userId, 'name' => 'Old internet bill', 'amount' => 900, 'due_date' => Carbon::today()->subDays(3)]);
        Bill::create(['user_id' => $userId, 'name' => 'Far future bill', 'amount' => 10, 'due_date' => Carbon::today()->addDays(60)]);
        VaultDocument::create(['user_id' => $userId, 'name' => 'Expired visa', 'type' => 'visa', 'expiry_date' => Carbon::today()->subDays(10)]);
        VaultDocument::create(['user_id' => $userId, 'name' => 'Valid passport', 'type' => 'passport', 'expiry_date' => Carbon::today()->addYears(2)]);

        // Whatever query string the caller sends, the briefing must not crash.
        $data = $this->withHeaders($h)->getJson('/api/daily-briefing?date=garbage')->assertOk()->json('data');

        $this->assertSame(['Old internet bill'], array_column($data['bills_due_soon'], 'name'));
        $this->assertSame(['Expired visa'], array_column($data['documents_expiring'], 'name'));
    }

    public function test_life_routes_are_in_the_menu_catalog_and_portfolio_writes_are_owner_only(): void
    {
        $paths = array_column(config('menu.fixed_routes'), 'path');
        $this->assertContains('/daily-briefing', $paths);
        $this->assertContains('/tasks-habits', $paths);
        $this->assertContains('/document-vault', $paths);

        config(['menu.manager_email' => 'owner@example.com']);
        $this->withHeaders($this->auth())->putJson('/api/portfolio-profile', ['name' => 'Hacker'])->assertStatus(403);
    }
}
