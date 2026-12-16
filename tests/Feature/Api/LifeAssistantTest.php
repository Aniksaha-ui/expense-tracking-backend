<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LifeAssistantTest extends TestCase
{
    use RefreshDatabase;

    private function aiReply(array $output): void
    {
        config(['services.financial_overview_ai.provider' => 'openai', 'services.financial_overview_ai.api_key' => 'test-key']);
        Http::fake(['api.openai.com/*' => Http::response(['output_text' => json_encode($output)])]);
    }

    private function token(): string
    {
        return $this->postJson('/api/auth/register', [
            'name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->json('data.token');
    }

    public function test_quick_add_returns_task_proposal_without_saving(): void
    {
        $this->aiReply(['items' => [['type' => 'task', 'title' => 'Pay rent', 'notes' => null, 'due_date' => '2026-12-20', 'priority' => 'high', 'frequency' => null, 'amount' => null, 'account_id' => null, 'category_id' => null, 'transaction_date' => null]]]);

        $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->postJson('/api/life-assistant/quick-add', ['text' => 'pay rent on the 20th'])
            ->assertOk()
            ->assertJsonPath('data.items.0.endpoint', '/tasks')
            ->assertJsonPath('data.items.0.payload.title', 'Pay rent');

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_quick_add_drops_expense_with_category_that_is_not_the_users(): void
    {
        $this->aiReply(['items' => [['type' => 'expense', 'title' => null, 'notes' => null, 'due_date' => null, 'priority' => null, 'frequency' => null, 'amount' => 250, 'account_id' => 9999, 'category_id' => 9999, 'transaction_date' => null]]]);

        $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->postJson('/api/life-assistant/quick-add', ['text' => 'lunch 250'])
            ->assertStatus(422);
    }

    public function test_summary_returns_text(): void
    {
        $this->aiReply(['summary' => 'Nothing urgent today.']);

        $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->postJson('/api/life-assistant/summary')
            ->assertOk()
            ->assertJsonPath('data.summary', 'Nothing urgent today.');
    }

    public function test_quick_add_shows_readable_error_when_ai_service_fails(): void
    {
        config(['services.financial_overview_ai.provider' => 'openai', 'services.financial_overview_ai.api_key' => 'test-key']);
        Http::fake(['api.openai.com/*' => Http::response([], 429)]);

        $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->postJson('/api/life-assistant/quick-add', ['text' => 'lunch 250'])
            ->assertStatus(502)
            ->assertJsonPath('msg', 'The AI service is unavailable right now. OpenAI returned HTTP 429. Please try again.');
    }

    public function test_quick_add_proposes_budget_update_keeping_carry_forward(): void
    {
        $token = $this->token();
        $userId = \App\Models\User::first()->id;
        $food = \App\Models\Category::where('user_id', $userId)->where('type', 'EXPENSE')->where('name', 'Food')->firstOrFail();
        \App\Models\Budget::create(['user_id' => $userId, 'category_id' => $food->id, 'period_type' => 'monthly', 'amount' => 4000, 'carry_forward' => true]);

        $this->aiReply(['items' => [['type' => 'budget', 'title' => null, 'notes' => null, 'due_date' => null, 'priority' => null, 'frequency' => null, 'amount' => 5000, 'account_id' => null, 'category_id' => $food->id, 'transaction_date' => null, 'period_type' => 'monthly']]]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/life-assistant/quick-add', ['text' => 'update budget to 5000 for food'])
            ->assertOk()
            ->assertJsonPath('data.items.0.endpoint', '/budgets')
            ->assertJsonPath('data.items.0.payload.amount', '5000.00')
            ->assertJsonPath('data.items.0.payload.carry_forward', true)
            ->assertJsonPath('data.items.0.detail', 'Monthly · currently 4,000.00');
    }

    private function blank(array $over): array
    {
        return $over + ['type' => 'unknown', 'title' => null, 'notes' => null, 'due_date' => null, 'priority' => null, 'frequency' => null, 'amount' => null,
            'account_id' => null, 'to_account_id' => null, 'category_id' => null, 'transaction_date' => null, 'period_type' => null, 'setting_field' => null, 'setting_value' => null];
    }

    public function test_quick_add_handles_recurring_transfer_folder_and_portfolio(): void
    {
        $token = $this->token();
        config(['menu.manager_email' => 'ann@example.com', 'menu.manager_user_id' => \App\Models\User::first()->id]);
        $auth = ['Authorization' => 'Bearer '.$token];
        $cash = $this->withHeaders($auth)->postJson('/api/accounts', ['name' => 'Cash Wallet', 'type' => 'CASH', 'opening_balance' => '1000.00'])->json('data.id');
        $bank = $this->withHeaders($auth)->postJson('/api/accounts', ['name' => 'Main Bank', 'type' => 'BANK', 'opening_balance' => '500.00'])->json('data.id');
        $rent = collect($this->withHeaders($auth)->getJson('/api/categories')->json('data'))->firstWhere('name', 'Rent')['id'];

        $this->aiReply(['items' => [
            $this->blank(['type' => 'recurring', 'title' => 'House rent', 'amount' => 15000, 'frequency' => 'monthly', 'category_id' => $rent, 'account_id' => $bank]),
            $this->blank(['type' => 'transfer', 'amount' => 500, 'account_id' => $bank, 'to_account_id' => $cash]),
            $this->blank(['type' => 'transfer', 'amount' => 300, 'account_id' => $cash, 'to_account_id' => $cash]),
            $this->blank(['type' => 'folder', 'title' => 'Invoices']),
            $this->blank(['type' => 'folder', 'title' => 'a/b']),
            $this->blank(['type' => 'portfolio', 'setting_field' => 'headline', 'setting_value' => 'Full-stack developer']),
            $this->blank(['type' => 'portfolio', 'setting_field' => 'email', 'setting_value' => 'not-an-email']),
        ]]);

        $items = $this->withHeaders($auth)->postJson('/api/life-assistant/quick-add', ['text' => 'many things'])->assertOk()->json('data.items');

        $this->assertCount(5, $items); // bad folder name and bad email are dropped
        $this->assertSame(['/recurring-expenses', 'MONTHLY', $bank], [$items[0]['endpoint'], $items[0]['payload']['frequency'], $items[0]['payload']['account_id']]);
        $this->assertSame([$bank, $cash], [$items[1]['payload']['from_account_id'], $items[1]['payload']['to_account_id']]);
        $this->assertNull($items[2]['payload']['to_account_id']); // same account both sides: user must pick again
        $this->assertSame(['/file-manager/folders', 'Invoices'], [$items[3]['endpoint'], $items[3]['payload']['name']]);
        $this->assertSame(['/portfolio-profile', 'PUT', 'Full-stack developer'], [$items[4]['endpoint'], $items[4]['method'], $items[4]['payload']['headline']]);
        $this->assertArrayHasKey('name', $items[4]['payload']); // endpoint requires name
    }

    public function test_quick_add_refuses_portfolio_changes_for_non_owner(): void
    {
        config(['menu.manager_email' => 'someone-else@example.com']);
        $this->aiReply(['items' => [$this->blank(['type' => 'portfolio', 'setting_field' => 'headline', 'setting_value' => 'Hacked'])]]);

        $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->postJson('/api/life-assistant/quick-add', ['text' => 'set my headline to Hacked'])
            ->assertStatus(422)
            ->assertJsonPath('msg', 'Only the site owner can change portfolio settings.');
    }

    public function test_quick_add_ignores_invalid_ai_dates(): void
    {
        $this->aiReply(['items' => [$this->blank(['type' => 'task', 'title' => 'Call bank', 'due_date' => 'next friday-ish'])]]);

        $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->postJson('/api/life-assistant/quick-add', ['text' => 'call bank'])
            ->assertOk()
            ->assertJsonPath('data.items.0.payload.due_date', null);
    }
}
