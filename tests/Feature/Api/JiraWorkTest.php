<?php

namespace Tests\Feature\Api;

use App\Models\JiraIntegration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class JiraWorkTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://acme.atlassian.net/rest/api/3';

    private int $connectionId;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $token = $this->postJson('/api/auth/register', [
            'name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->json('data.token');
        $this->withHeader('Authorization', 'Bearer '.$token);
        $this->connectionId = $this->connectionFor(User::where('email', 'ann@example.com')->value('id'));
    }

    private function connectionFor(int $userId): int
    {
        return JiraIntegration::create(['user_id' => $userId, 'base_url' => 'https://acme.atlassian.net', 'email' => 'ann@example.com', 'api_token' => 'secret'])->id;
    }

    private function fakeJira(array $responses): void
    {
        Http::fake([self::API.'/myself' => Http::response(['accountId' => 'me-1']), ...$responses]);
    }

    public function test_all_pages_of_spaces_are_listed(): void
    {
        $this->fakeJira([self::API.'/project/search*' => Http::sequence()
            ->push(['values' => [['key' => 'AAA', 'name' => 'Alpha', 'projectTypeKey' => 'software']], 'isLast' => false])
            ->push(['values' => [['key' => 'BBB', 'name' => 'Beta']], 'isLast' => true])]);

        $this->getJson('/api/jira-work/projects?connection_id='.$this->connectionId)
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.type', 'software')->assertJsonPath('data.1.key', 'BBB');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'startAt=1&'));
    }

    public function test_issue_types_include_their_statuses(): void
    {
        $this->fakeJira([self::API.'/project/AAA/statuses' => Http::response([['id' => 10, 'name' => 'Epic', 'subtask' => false, 'statuses' => [['id' => 1, 'name' => 'To Do']]]])]);

        $this->getJson('/api/jira-work/projects/AAA/issue-types?connection_id='.$this->connectionId)
            ->assertOk()->assertJsonPath('data.0.name', 'Epic')->assertJsonPath('data.0.statuses.0.id', '1');
    }

    public function test_issues_follow_the_next_page_token(): void
    {
        $this->fakeJira([self::API.'/search/jql' => Http::sequence()
            ->push(['issues' => [['key' => 'AAA-2']], 'nextPageToken' => 'next'])
            ->push(['issues' => [['key' => 'AAA-1']]])]);

        $this->getJson('/api/jira-work/issues?project=AAA&connection_id='.$this->connectionId)->assertOk()->assertJsonCount(2, 'data');
        Http::assertSent(fn (Request $request) => ($request->data()['nextPageToken'] ?? null) === 'next');
    }

    public function test_an_epic_is_created_and_a_failed_status_change_is_only_a_warning(): void
    {
        $this->fakeJira([
            self::API.'/issue' => Http::response(['key' => 'AAA-3'], 201),
            self::API.'/issue/AAA-3?*' => Http::response(['fields' => ['status' => ['id' => '1']]]),
            self::API.'/issue/AAA-3/transitions' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['transitions' => [['id' => '21', 'to' => ['id' => '2']]]])
                : Http::response(['errorMessages' => ['A field is required']], 400),
        ]);

        $this->postJson('/api/jira-work/issues', ['connection_id' => $this->connectionId, 'project' => 'AAA', 'issue_type_id' => '10', 'summary' => 'Launch', 'description' => "One\nTwo", 'status_id' => '2', 'assign_to_me' => true])
            ->assertCreated()->assertJsonPath('data.key', 'AAA-3')
            ->assertJsonPath('data.warning', 'AAA-3 was created, but its status could not be set.');
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/issue'
            && $request['fields']['issuetype']['id'] === '10'
            && $request['fields']['assignee']['accountId'] === 'me-1'
            && count($request['fields']['description']['content']) === 2);
    }

    public function test_a_space_is_created_with_the_connected_account_as_lead(): void
    {
        $this->fakeJira([self::API.'/project' => Http::response(['id' => 1, 'key' => 'NEW'], 201)]);

        $this->postJson('/api/jira-work/projects', ['connection_id' => $this->connectionId, 'name' => 'New space', 'key' => 'new'])->assertStatus(422);
        $this->postJson('/api/jira-work/projects', ['connection_id' => $this->connectionId, 'name' => 'New space', 'key' => 'NEW'])
            ->assertCreated()->assertJsonPath('data.key', 'NEW');
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/project' && $request['leadAccountId'] === 'me-1');
    }

    public function test_text_becomes_a_cleaned_draft_and_nothing_reaches_jira(): void
    {
        config(['services.financial_overview_ai.provider' => 'openai', 'services.financial_overview_ai.api_key' => 'test-key']);
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push(['output_text' => json_encode(['groups' => [
                ['epic' => ' Launch ', 'description' => '', 'tasks' => [['summary' => 'Write copy', 'description' => ''], ['summary' => ' ', 'description' => 'x']]],
                ['epic' => '', 'description' => '', 'tasks' => []],
            ]])])
            ->push(['output_text' => json_encode(['groups' => []])])
            ->push([], 500)]);

        $this->postJson('/api/jira-work/draft', ['text' => 'launch the site'])->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.epic', 'Launch')->assertJsonCount(1, 'data.0.tasks');
        $this->postJson('/api/jira-work/draft', ['text' => 'hello'])->assertStatus(422);
        $this->postJson('/api/jira-work/draft', ['text' => 'launch the site'])->assertStatus(502);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'atlassian'));
    }

    public function test_the_daily_format_is_read_without_the_ai(): void
    {
        Http::fake();
        $draft = fn (string $text) => $this->postJson('/api/jira-work/draft', ['text' => $text]);

        $draft("2026-12-01\nD(Done) Task 1  1h\nP(Pending) task 2   1h 30m\nT(todo) Tash 3 1.5h\n\n2026-12-02\nd Fix 2h bug\nT: Call Ann 20m")->assertOk()
            ->assertJsonPath('data.0.date', '2026-12-01')
            ->assertJsonPath('data.0.tasks', [
                ['summary' => 'Task 1', 'description' => '', 'status' => 'done', 'minutes' => 60],
                ['summary' => 'task 2', 'description' => '', 'status' => 'indeterminate', 'minutes' => 90],
                ['summary' => 'Tash 3', 'description' => '', 'status' => 'new', 'minutes' => 90],
            ])
            ->assertJsonPath('data.1.date', '2026-12-02')
            ->assertJsonPath('data.1.tasks.0.summary', 'Fix 2h bug')->assertJsonPath('data.1.tasks.0.minutes', null)
            ->assertJsonPath('data.1.tasks.1.minutes', 20);
        $draft("2026-12-01\nD Task 1h\nDeploy the app")->assertStatus(422)->assertJsonPath('msg', 'Line 3 could not be read: "Deploy the app". Write it like: D(Done) Task name 1h');
        $draft("2026-13-01\nD Task")->assertStatus(422);
        $draft('2026-12-01')->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_done_work_is_logged_on_its_date_then_moved_to_done(): void
    {
        $this->fakeJira([
            self::API.'/issue' => Http::response(['key' => 'AAA-4'], 201),
            self::API.'/issue/AAA-4?*' => Http::response(['fields' => ['status' => ['statusCategory' => ['key' => 'new']]]]),
            self::API.'/issue/AAA-4' => Http::response(['errors' => ['duedate' => 'Not on screen']], 400),
            self::API.'/issue/AAA-4/worklog' => Http::response([], 201),
            self::API.'/issue/AAA-4/transitions' => Http::response(['transitions' => [['id' => '11', 'to' => ['statusCategory' => ['key' => 'new']]], ['id' => '31', 'to' => ['statusCategory' => ['key' => 'done']]]]]),
        ]);

        $this->postJson('/api/jira-work/issues', ['connection_id' => $this->connectionId, 'project' => 'AAA', 'issue_type_id' => '10', 'summary' => 'Task 1', 'status_category' => 'done', 'date' => '2026-12-01', 'minutes' => 60])
            ->assertCreated()->assertJsonPath('data.warning', 'AAA-4 was created, but its due date could not be set.');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/worklog') && $request['timeSpentSeconds'] === 3600 && $request['started'] === '2026-12-01T12:00:00.000+0000');
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/transitions') && $request['transition']['id'] === '31');
    }

    public function test_open_work_gets_a_time_estimate(): void
    {
        $this->fakeJira([self::API.'/issue' => Http::response(['key' => 'AAA-5'], 201), self::API.'/issue/AAA-5' => Http::response(null, 204)]);

        $this->postJson('/api/jira-work/issues', ['connection_id' => $this->connectionId, 'project' => 'AAA', 'issue_type_id' => '10', 'summary' => 'Task 2', 'minutes' => 90])
            ->assertCreated()->assertJsonPath('data.warning', null);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->data() === ['fields' => ['timetracking' => ['originalEstimate' => '90m']]]);
    }

    public function test_formatted_descriptions_are_flagged_and_left_alone_unless_changed(): void
    {
        $paragraph = fn (array $text) => ['type' => 'paragraph', 'content' => [['type' => 'text', ...$text]]];
        $this->fakeJira([
            self::API.'/issue/AAA-1?*' => Http::sequence()
                ->push(['fields' => ['summary' => 'Plain', 'description' => ['content' => [$paragraph(['text' => 'One']), ['type' => 'paragraph'], $paragraph(['text' => 'Two'])]], 'parent' => ['key' => 'AAA-9']]])
                ->push(['fields' => ['summary' => 'Rich', 'description' => ['content' => [['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [$paragraph(['text' => 'A'])]], ['type' => 'listItem', 'content' => [$paragraph(['text' => 'B'])]]]]]]]])
                ->push(['fields' => ['summary' => 'Empty', 'description' => null]]),
            self::API.'/issue/AAA-1' => Http::response(null, 204),
        ]);
        $url = '/api/jira-work/issues/AAA-1?connection_id='.$this->connectionId;

        $this->getJson($url)->assertOk()->assertJsonPath('data.description', "One\n\nTwo")->assertJsonPath('data.has_formatting', false)->assertJsonPath('data.parent_key', 'AAA-9');
        $this->getJson($url)->assertJsonPath('data.description', "A\nB")->assertJsonPath('data.has_formatting', true);
        $this->getJson($url)->assertJsonPath('data.description', '')->assertJsonPath('data.has_formatting', false);

        $this->putJson('/api/jira-work/issues/AAA-1', ['connection_id' => $this->connectionId, 'summary' => 'Renamed'])->assertOk();
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->data() === ['fields' => ['summary' => 'Renamed']]);
        $this->putJson('/api/jira-work/issues/AAA-1', ['connection_id' => $this->connectionId])->assertStatus(422);
    }

    public function test_an_issue_is_deleted_and_jira_refusals_are_shown(): void
    {
        $this->fakeJira([self::API.'/issue/AAA-1' => Http::sequence()->push(null, 204)->push(['errorMessages' => ['The issue has subtasks.']], 400)]);

        $this->deleteJson('/api/jira-work/issues/AAA-1', ['connection_id' => $this->connectionId])->assertOk();
        $this->deleteJson('/api/jira-work/issues/AAA-1', ['connection_id' => $this->connectionId])
            ->assertStatus(422)->assertJsonPath('msg', 'Jira could not delete the issue: The issue has subtasks.');
        $this->deleteJson('/api/jira-work/issues/bad', ['connection_id' => $this->connectionId])->assertNotFound();
    }

    public function test_jira_being_unreachable_is_a_readable_error(): void
    {
        $this->fakeJira([self::API.'/project/search*' => Http::failedConnection()]);

        $this->getJson('/api/jira-work/projects?connection_id='.$this->connectionId)->assertStatus(422);
    }

    public function test_another_users_connection_cannot_be_used(): void
    {
        Http::fake();
        $other = $this->connectionFor(User::factory()->create()->id);

        $this->getJson('/api/jira-work/projects?connection_id='.$other)->assertStatus(422);
        Http::assertNothingSent();
    }
}
