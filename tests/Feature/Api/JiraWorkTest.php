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
        return JiraIntegration::create(['user_id' => $userId, 'base_url' => 'https://acme.atlassian.net', 'email' => 'ann@example.com', 'api_token' => 'secret', 'workspaces' => [['key' => 'AAA', 'name' => 'Alpha']]])->id;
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
        $this->getJson('/api/jira-achievements')->assertJsonPath('data.0.workspaces.*.key', ['AAA', 'NEW']);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/project' && $request['leadAccountId'] === 'me-1');
    }

    public function test_entries_are_only_accepted_in_the_users_saved_workspaces(): void
    {
        $this->fakeJira([self::API.'/issue' => Http::response(['key' => 'BBB-1'], 201)]);
        $entry = ['connection_id' => $this->connectionId, 'project' => 'BBB', 'issue_type_id' => '10', 'summary' => 'Task'];
        $save = fn (int $connection, array $workspaces) => $this->putJson('/api/jira-work/workspaces', ['connection_id' => $connection, 'workspaces' => $workspaces]);
        $beta = ['key' => 'BBB', 'name' => 'Beta'];

        $this->postJson('/api/jira-work/issues', $entry)->assertStatus(422)->assertJsonPath('msg', 'Add BBB to your workspaces before making entries in it.');
        Http::assertNotSent(fn (Request $request) => $request->url() === self::API.'/issue');
        $save($this->connectionId, [['key' => 'b"', 'name' => 'Bad']])->assertStatus(422);
        $save($this->connectionFor(User::factory()->create()->id), [$beta])->assertNotFound();
        $save($this->connectionId, [$beta])->assertOk();
        $this->getJson('/api/jira-achievements')->assertJsonPath('data.0.workspaces', [$beta]);
        $this->postJson('/api/jira-work/issues', $entry)->assertCreated();

        $connection = ['id' => $this->connectionId, 'email' => 'ann@example.com'];
        $this->putJson('/api/jira-achievements', [...$connection, 'base_url' => 'https://acme.atlassian.net/'])->assertOk();
        $this->getJson('/api/jira-achievements')->assertJsonPath('data.0.workspaces', [$beta]);
        $this->putJson('/api/jira-achievements', [...$connection, 'base_url' => 'https://other.atlassian.net'])->assertOk();
        $this->getJson('/api/jira-achievements')->assertJsonPath('data.0.workspaces', null);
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

    public function test_a_work_log_is_read_without_the_ai(): void
    {
        Http::fake();
        $read = fn (string $text) => $this->postJson('/api/jira-work/read-log', ['text' => $text]);
        $task = fn (string $summary, ?int $minutes, string $status = 'done') => ['summary' => $summary, 'status' => $status, 'minutes' => $minutes];

        $read("10-10-2026\ntask 1 1h\ntask 2 - 1h 30m\n\n2026-12-01\nD(Done) Task 1  1h\nP(Pending) task 2   1.5h\nt(todo) Tash 3 20m\nT Call Ann\nFix 2h bug\np value check 1h\n10-10-2026\nlate entry 15m")->assertOk()
            ->assertJsonPath('data', [
                ['date' => '2026-10-10', 'tasks' => [$task('task 1', 60), $task('task 2', 90), $task('late entry', 15)]],
                ['date' => '2026-12-01', 'tasks' => [$task('Task 1', 60), $task('task 2', 90, 'indeterminate'), $task('Tash 3', 20, 'new'), $task('Call Ann', null, 'new'), $task('Fix 2h bug', null), $task('p value check', 60)]],
            ]);
        $read("task 1 1h\n10-10-2026")->assertStatus(422)->assertJsonPath('msg', 'Line 1: start with a date (dd-mm-yyyy), then add tasks under it.');
        $read("10-10-2026\n\n1h")->assertStatus(422)->assertJsonPath('msg', 'Line 3: "1h" has no task title.');
        $read("31-02-2026\ntask 1h")->assertStatus(422)->assertJsonPath('msg', 'Line 1: "31-02-2026" is not a valid date. Use dd-mm-yyyy.');
        $read('10-10-2026')->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_dates_estimate_and_time_spent_are_saved_before_the_status(): void
    {
        $this->fakeJira([
            self::API.'/issue' => Http::response(['key' => 'AAA-4'], 201),
            self::API.'/field' => Http::response([['id' => 'customfield_10015', 'name' => 'Start date', 'schema' => ['type' => 'date']]]),
            self::API.'/issue/AAA-4?*' => Http::response(['fields' => ['status' => ['statusCategory' => ['key' => 'new']]]]),
            self::API.'/issue/AAA-4' => fn (Request $request) => isset($request['fields']['duedate']) ? Http::response(['errors' => ['duedate' => 'Not on screen']], 400) : Http::response(null, 204),
            self::API.'/issue/AAA-4/worklog' => Http::response([], 201),
            self::API.'/issue/AAA-4/transitions' => Http::response(['transitions' => [['id' => '11', 'to' => ['statusCategory' => ['key' => 'new']]], ['id' => '31', 'to' => ['statusCategory' => ['key' => 'done']]]]]),
        ]);
        $values = ['connection_id' => $this->connectionId, 'project' => 'AAA', 'issue_type_id' => '10', 'summary' => 'Task 1', 'status_category' => 'done', 'start_date' => '2026-10-10', 'due_date' => '2026-10-11', 'estimate_minutes' => 90, 'spent_minutes' => 60];

        $this->postJson('/api/jira-work/issues', [...$values, 'due_date' => '2026-10-09'])->assertStatus(422);
        $this->postJson('/api/jira-work/issues', $values)
            ->assertCreated()->assertJsonPath('data.warning', 'AAA-4 was created, but its due date could not be set.');
        $sent = fn (array $fields) => Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->data() === ['fields' => $fields]);
        $sent(['customfield_10015' => '2026-10-10']);
        $sent(['timetracking' => ['originalEstimate' => '90m']]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/worklog') && $request['timeSpentSeconds'] === 3600 && $request['started'] === '2026-10-10T12:00:00.000+0000');
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/transitions') && $request['transition']['id'] === '31');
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
