<?php

namespace App\Http\Controllers\Api;

use App\Contracts\AiAnalysisProvider;
use App\Http\Controllers\Controller;
use App\Models\JiraIntegration;
use App\Services\JiraAchievementService;
use App\Services\JiraTextParser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Manage Jira spaces and issues through one of the user's saved Jira connections. */
class JiraWorkController extends Controller
{
    private const SPACE_KEY = '/^[A-Z][A-Z0-9_]*$/';

    private const ISSUE_KEY = '/^[A-Z][A-Z0-9_]*-\d+$/';

    public function __construct(private JiraAchievementService $jira) {}

    /** Every space (Jira's API still calls them projects) the connected account can see. */
    public function projects(Request $request): JsonResponse
    {
        return $this->call($request, function (array $c) {
            $spaces = [];
            do {
                $page = $this->ok($c['client']->get($c['api_base'].'/rest/api/3/project/search', ['startAt' => count($spaces), 'maxResults' => 100, 'orderBy' => 'name']), 'load spaces');
                $values = $page->json('values', []);
                foreach ($values as $project) {
                    $spaces[] = ['key' => $project['key'], 'name' => $project['name'] ?? $project['key'], 'type' => $project['projectTypeKey'] ?? null];
                }
            } while ($values && ! $page->json('isLast', true));

            return $spaces;
        });
    }

    /** Saves the workspaces (Jira spaces) the user wants to make entries in. */
    public function saveWorkspaces(Request $request): JsonResponse
    {
        $data = $request->validate([
            'connection_id' => ['required', 'integer'],
            'workspaces' => ['present', 'array', 'max:500'],
            'workspaces.*.key' => ['required', 'string', 'distinct', 'regex:'.self::SPACE_KEY],
            'workspaces.*.name' => ['required', 'string', 'max:255'],
        ]);
        $integration = JiraIntegration::where('user_id', auth()->id())->findOrFail($data['connection_id']);
        $integration->update(['workspaces' => $data['workspaces']]);

        return $this->successResponse($integration->workspaces, 'Workspaces saved.');
    }

    /** Creates a team-managed Kanban space, whose issue types include Epic and Task, and adds it to the user's workspaces. */
    public function storeProject(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'key' => ['required', 'string', 'regex:/^[A-Z][A-Z0-9]{1,9}$/'],
        ]);

        return $this->call($request, function (array $c, JiraIntegration $integration) use ($data) {
            $key = $this->ok($c['client']->post($c['api_base'].'/rest/api/3/project', [
                'name' => $data['name'],
                'key' => $data['key'],
                'projectTypeKey' => 'software',
                'projectTemplateKey' => 'com.pyxis.greenhopper.jira:gh-simplified-agility-kanban',
                'leadAccountId' => data_get($c, 'me.accountId'),
            ]), 'create the space')->json('key');

            $integration->update(['workspaces' => [...$integration->workspaces ?? [], ['key' => $key, 'name' => $data['name']]]]);

            return ['key' => $key, 'name' => $data['name'], 'type' => 'software'];
        }, 201);
    }

    /** Reads a pasted work log into days and tasks for the user to preview; nothing is sent to Jira or the AI. */
    public function readLog(Request $request, JiraTextParser $parser): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:5000']]);
        try {
            return $this->successResponse($parser->parse($data['text']));
        } catch (\DomainException $exception) {
            return $this->errorResponse($exception->getMessage(), status: 422);
        }
    }

    /** Turns free text into epics and tasks for the user to review; nothing is sent to Jira here. */
    public function draft(Request $request, AiAnalysisProvider $ai): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'min:3', 'max:5000']]);
        $object = fn (array $properties) => ['type' => 'object', 'additionalProperties' => false, 'properties' => $properties, 'required' => array_keys($properties)];
        $string = ['type' => 'string'];

        try {
            $result = $ai->complete(
                "Turn the user's text into Jira work. Return groups: each group is one epic with its tasks. If the text describes a goal, feature or project, name the epic after it and break it into 3 to 8 concrete, actionable tasks. "
                .'If the text already lists tasks, keep every listed task and do not add others; use an epic only when the text names one or the tasks clearly belong to one goal. For tasks that belong to no epic use a group with an empty epic string. '
                .'At most 5 groups and 20 tasks per group. Summaries are short and imperative (max 120 characters). Descriptions are one or two plain-text sentences, or an empty string. Write in the language of the text. Never invent dates, people or numbers. If the text contains no work, return no groups.',
                $data['text'],
                $object(['groups' => ['type' => 'array', 'items' => $object([
                    'epic' => $string,
                    'description' => $string,
                    'tasks' => ['type' => 'array', 'items' => $object(['summary' => $string, 'description' => $string])],
                ])]]),
                'jira_work_draft',
                4000,
            );
        } catch (\Throwable $exception) {
            report($exception);

            return $this->errorResponse('The AI service could not draft this. Please try again, or shorten the text.', status: 502);
        }

        $clean = fn (mixed $value, int $max) => is_string($value) ? mb_substr(trim(preg_replace('/\s+/u', ' ', $value) ?? ''), 0, $max) : '';
        $groups = collect($result['groups'] ?? [])->take(5)->map(fn (array $group) => [
            'epic' => $clean($group['epic'] ?? '', 255),
            'description' => $clean($group['description'] ?? '', 2000),
            'tasks' => collect($group['tasks'] ?? [])->take(20)
                ->map(fn (array $task) => ['summary' => $clean($task['summary'] ?? '', 255), 'description' => $clean($task['description'] ?? '', 2000)])
                ->filter(fn (array $task) => $task['summary'] !== '')->values(),
        ])->filter(fn (array $group) => $group['epic'] !== '' || $group['tasks']->isNotEmpty())->values();

        return $groups->isEmpty()
            ? $this->errorResponse('No work was found in that text. Describe a goal or list some tasks.', status: 422)
            : $this->successResponse($groups);
    }

    /** Issue types of one space, with the statuses each type can have and the fields Jira requires to create it. */
    public function issueTypes(Request $request, string $key): JsonResponse
    {
        abort_unless(preg_match(self::SPACE_KEY, $key), 404);

        return $this->call($request, function (array $c, JiraIntegration $integration) use ($key) {
            $types = collect($this->ok($c['client']->get($c['api_base'].'/rest/api/3/project/'.$key.'/statuses'), 'load issue types')->json());
            $metadata = Http::pool(fn (Pool $pool) => $types->map(fn (array $type) => $pool->as((string) $type['id'])->acceptJson()
                ->withBasicAuth(trim($integration->email), trim($integration->api_token))->timeout(30)
                ->get($this->createFieldsUrl($c, $key, (string) $type['id'])))->all());

            return $types->map(function (array $type) use ($metadata) {
                $response = $metadata[$type['id']] ?? null;

                return [
                    'id' => (string) $type['id'],
                    'name' => $type['name'],
                    'subtask' => (bool) ($type['subtask'] ?? false),
                    'statuses' => collect($type['statuses'] ?? [])->map(fn (array $status) => ['id' => (string) $status['id'], 'name' => $status['name']])->values(),
                    // An account that may not create issues has no metadata, but can still use the board.
                    'fields' => $response instanceof Response && $response->successful() ? $this->requiredFields($response) : [],
                ];
            })->values();
        });
    }

    private function createFieldsUrl(array $c, string $project, string $typeId): string
    {
        return $c['api_base'].'/rest/api/3/issue/createmeta/'.$project.'/issuetypes/'.$typeId.'?maxResults=200';
    }

    /** What Jira requires to create an issue, beyond what every form already asks for. */
    private function requiredFields(Response $metadata): array
    {
        return collect($metadata->json('fields', []))
            ->filter(fn (array $field) => $field['required'] && ! in_array($field['fieldId'], ['project', 'issuetype', 'summary', 'parent', 'reporter'], true)
                // Jira fills in its own default; it is only worth showing when there is a list to choose from.
                && (! empty($field['allowedValues']) || empty($field['hasDefaultValue'])))
            ->map(fn (array $field) => [
                'id' => $field['fieldId'],
                'name' => $field['name'],
                // shortcut: people pickers and date-times are sent as typed, add them when a space requires one.
                'type' => $field['fieldId'] === 'description' || str_ends_with(data_get($field, 'schema.custom', ''), ':textarea') ? 'textarea' : data_get($field, 'schema.type'),
                'options' => collect($field['allowedValues'] ?? [])->map(fn (array $option) => ['id' => (string) $option['id'], 'name' => $option['value'] ?? $option['name'] ?? (string) $option['id']])->values()->all(),
                'default' => (string) (data_get($field, 'defaultValue.id') ?? data_get($field, 'defaultValue.0.id')),
            ])->values()->all();
    }

    /** The shape Jira expects for a value typed or chosen in one of the requiredFields(). */
    private function toJiraValue(array $field, string $value): mixed
    {
        $value = $field['options'] ? ['id' => $value] : $value;

        return match ($field['type']) {
            'array' => [$value],
            'number' => (float) $value,
            'textarea' => $this->toAdf($value),
            default => $value,
        };
    }

    public function issues(Request $request): JsonResponse
    {
        $data = $request->validate(['project' => ['required', 'string', 'regex:'.self::SPACE_KEY]]);

        return $this->call($request, function (array $c) use ($data) {
            $issues = [];
            $token = null;
            // shortcut: newest 1000 issues only, add server-side search when a space outgrows that.
            for ($page = 0; $page < 10; $page++) {
                $response = $this->ok($c['client']->post($c['api_base'].'/rest/api/3/search/jql', [
                    'jql' => 'project = "'.$data['project'].'" ORDER BY updated DESC',
                    'maxResults' => 100,
                    'fields' => ['summary', 'status', 'issuetype', 'parent', 'assignee', 'updated'],
                    ...($token ? ['nextPageToken' => $token] : []),
                ]), 'load issues');
                array_push($issues, ...$response->json('issues', []));
                if (! $token = $response->json('nextPageToken')) {
                    break;
                }
            }

            return collect($issues)->map(fn (array $issue) => [
                'key' => $issue['key'],
                'summary' => data_get($issue, 'fields.summary', ''),
                'type' => data_get($issue, 'fields.issuetype.name'),
                'status' => data_get($issue, 'fields.status.name'),
                'status_category' => data_get($issue, 'fields.status.statusCategory.key'),
                'parent_key' => data_get($issue, 'fields.parent.key'),
                'parent_summary' => data_get($issue, 'fields.parent.fields.summary'),
                'assignee' => data_get($issue, 'fields.assignee.displayName'),
                'updated' => data_get($issue, 'fields.updated'),
            ])->values();
        });
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'project' => ['required', 'string', 'regex:'.self::SPACE_KEY],
            'issue_type_id' => ['required', 'string', 'max:50', 'regex:/^\d+$/'],
            'summary' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
            'parent_key' => ['nullable', 'string', 'regex:'.self::ISSUE_KEY],
            'status_id' => ['nullable', 'string', 'max:50'],
            'status_category' => ['nullable', 'in:new,indeterminate,done'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', ...($request->filled('start_date') ? ['after_or_equal:start_date'] : [])],
            'estimate_minutes' => ['nullable', 'integer', 'min:1', 'max:60000'],
            'spent_minutes' => ['nullable', 'integer', 'min:1', 'max:60000'],
            'assign_to_me' => ['boolean'],
            'required_fields' => ['array'],
            'required_fields.*' => ['nullable', 'string', 'max:20000'],
        ]);

        return $this->call($request, function (array $c, JiraIntegration $integration) use ($data) {
            if (! in_array($data['project'], array_column($integration->workspaces ?? [], 'key'), true)) {
                throw new \RuntimeException("Add {$data['project']} to your workspaces before making entries in it.");
            }
            $fields = ['project' => ['key' => $data['project']], 'issuetype' => ['id' => $data['issue_type_id']], 'summary' => $data['summary']];
            if (! empty($data['description'])) {
                $fields['description'] = $this->toAdf($data['description']);
            }
            if (! empty($data['parent_key'])) {
                $fields['parent'] = ['key' => $data['parent_key']];
            }
            if ($data['assign_to_me'] ?? false) {
                $fields['assignee'] = ['accountId' => data_get($c, 'me.accountId')];
            }
            $given = array_filter($data['required_fields'] ?? [], 'filled') + ['duedate' => $data['due_date'] ?? null];
            foreach ($this->requiredFields($this->ok($c['client']->get($this->createFieldsUrl($c, $data['project'], $data['issue_type_id'])), 'load the required fields')) as $field) {
                if (filled($given[$field['id']] ?? null)) {
                    $fields += [$field['id'] => $this->toJiraValue($field, $given[$field['id']])];
                }
            }
            $key = $this->ok($c['client']->post($c['api_base'].'/rest/api/3/issue', ['fields' => $fields]), 'create the issue')->json('key');

            // The issue exists from here on, so failures are warnings: an error would invite a retry and a duplicate.
            $warnings = [];
            $attempt = function (string $what, callable $step) use (&$warnings, $key) {
                try {
                    $warnings[] = $step();
                } catch (\RuntimeException|ConnectionException) {
                    $warnings[] = "$key was created, but its $what could not be set.";
                }
            };
            $issueUrl = $c['api_base'].'/rest/api/3/issue/'.$key;
            $edit = function (array $fields) use ($c, $issueUrl) {
                $this->ok($c['client']->put($issueUrl, ['fields' => $fields]), 'update the issue');
            };
            if (! empty($data['due_date']) && ! isset($fields['duedate'])) {
                $attempt('due date', fn () => $edit(['duedate' => $data['due_date']]));
            }
            if (! empty($data['start_date'])) {
                $attempt('start date', fn () => $edit([$this->startDateField($c) => $data['start_date']]));
            }
            if (! empty($data['estimate_minutes'])) {
                $attempt('original estimate', fn () => $edit(['timetracking' => ['originalEstimate' => $data['estimate_minutes'].'m']]));
            }
            if (! empty($data['spent_minutes'])) {
                $attempt('time spent', function () use ($c, $issueUrl, $data) {
                    // Midday UTC keeps the work on the right day in any nearby timezone.
                    $day = $data['start_date'] ?? $data['due_date'] ?? now()->toDateString();
                    $this->ok($c['client']->post($issueUrl.'/worklog', ['started' => $day.'T12:00:00.000+0000', 'timeSpentSeconds' => $data['spent_minutes'] * 60]), 'log the time');
                });
            }
            // Last, because some workflows lock finished issues.
            if (! empty($data['status_id'])) {
                $attempt('status', fn () => $this->moveTo($c, $key, 'id', $data['status_id']));
            } elseif (! empty($data['status_category'])) {
                $attempt('status', fn () => $this->moveTo($c, $key, 'statusCategory.key', $data['status_category']));
            }
            $warning = implode(' ', array_filter($warnings)) ?: null;

            return ['key' => $key, 'warning' => $warning];
        }, 201);
    }

    /** The editable fields of one issue. */
    public function show(Request $request, string $key): JsonResponse
    {
        abort_unless(preg_match(self::ISSUE_KEY, $key), 404);

        return $this->call($request, function (array $c) use ($key) {
            $fields = $this->ok($c['client']->get($c['api_base'].'/rest/api/3/issue/'.$key, ['fields' => 'summary,description,parent']), 'load the issue')->json('fields', []);
            $paragraphs = data_get($fields, 'description.content', []);

            return [
                'summary' => $fields['summary'] ?? '',
                'description' => collect($paragraphs)->map(fn (array $node) => $this->plainText($node))->implode("\n"),
                // True when saving the description as plain text would lose something (lists, links, bold, images...).
                'has_formatting' => collect($paragraphs)->contains(fn (array $node) => $node['type'] !== 'paragraph'
                    || collect($node['content'] ?? [])->contains(fn (array $child) => ! in_array($child['type'], ['text', 'hardBreak'], true) || ! empty($child['marks']))),
                'parent_key' => data_get($fields, 'parent.key'),
            ];
        });
    }

    /** Updates only the fields that were sent, so an untouched description keeps its Jira formatting. */
    public function update(Request $request, string $key): JsonResponse
    {
        abort_unless(preg_match(self::ISSUE_KEY, $key), 404);
        $data = $request->validate([
            'summary' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'parent_key' => ['sometimes', 'required', 'string', 'regex:'.self::ISSUE_KEY],
        ]);
        if (! $data) {
            return $this->errorResponse('Nothing was changed.', status: 422);
        }

        return $this->call($request, function (array $c) use ($key, $data) {
            $fields = array_intersect_key($data, ['summary' => true]);
            if (array_key_exists('description', $data)) {
                $fields['description'] = filled($data['description']) ? $this->toAdf($data['description']) : null;
            }
            if (isset($data['parent_key'])) {
                $fields['parent'] = ['key' => $data['parent_key']];
            }
            $this->ok($c['client']->put($c['api_base'].'/rest/api/3/issue/'.$key, ['fields' => $fields]), 'update the issue');

            return ['key' => $key];
        });
    }

    /** Permanently deletes one issue. Jira refuses when it still has sub-tasks, which protects them. */
    public function destroy(Request $request, string $key): JsonResponse
    {
        abort_unless(preg_match(self::ISSUE_KEY, $key), 404);

        return $this->call($request, function (array $c) use ($key) {
            $this->ok($c['client']->delete($c['api_base'].'/rest/api/3/issue/'.$key), 'delete the issue');

            return ['key' => $key];
        });
    }

    /** Jira Cloud v3 only accepts descriptions in Atlassian Document Format; one paragraph per line. */
    private function toAdf(string $text): array
    {
        return ['type' => 'doc', 'version' => 1, 'content' => collect(preg_split('/\R/', $text))
            ->map(fn (string $line) => $line === '' ? ['type' => 'paragraph'] : ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $line]]])->all()];
    }

    private function plainText(array $node): string
    {
        return match ($node['type'] ?? '') {
            'text' => $node['text'] ?? '',
            'hardBreak' => "\n",
            'mention', 'emoji' => data_get($node, 'attrs.text', ''),
            'inlineCard', 'blockCard' => data_get($node, 'attrs.url', ''),
            'bulletList', 'orderedList', 'listItem', 'blockquote', 'panel', 'table', 'tableRow' => collect($node['content'] ?? [])->map(fn (array $child) => $this->plainText($child))->implode("\n"),
            default => collect($node['content'] ?? [])->map(fn (array $child) => $this->plainText($child))->implode(''),
        };
    }

    public function transitions(Request $request, string $key): JsonResponse
    {
        abort_unless(preg_match(self::ISSUE_KEY, $key), 404);

        return $this->call($request, fn (array $c) => collect($this->ok($c['client']->get($c['api_base'].'/rest/api/3/issue/'.$key.'/transitions'), 'load statuses')->json('transitions', []))
            ->map(fn (array $t) => ['id' => (string) $t['id'], 'name' => $t['name'], 'to' => data_get($t, 'to.name')])->values());
    }

    public function transition(Request $request, string $key): JsonResponse
    {
        abort_unless(preg_match(self::ISSUE_KEY, $key), 404);
        $data = $request->validate(['transition_id' => ['required', 'string', 'max:50']]);

        return $this->call($request, function (array $c) use ($key, $data) {
            $this->ok($c['client']->post($c['api_base'].'/rest/api/3/issue/'.$key.'/transitions', ['transition' => ['id' => $data['transition_id']]]), 'change the status');

            return ['key' => $key];
        });
    }

    /** "Start date" is a custom field whose id differs per Jira site. */
    private function startDateField(array $c): string
    {
        return Cache::remember('jira_start_date_field:'.$c['api_base'], now()->addDay(), function () use ($c) {
            $field = collect($this->ok($c['client']->get($c['api_base'].'/rest/api/3/field'), 'load fields')->json())
                ->first(fn (array $field) => strtolower($field['name'] ?? '') === 'start date' && data_get($field, 'schema.type') === 'date');

            return $field['id'] ?? throw new \RuntimeException('This Jira site has no start date field.');
        });
    }

    /** Applies the first transition whose target status has the wanted id or category; returns a warning when the workflow has no direct path. */
    private function moveTo(array $c, string $key, string $property, string $wanted): ?string
    {
        $current = $c['client']->get($c['api_base'].'/rest/api/3/issue/'.$key, ['fields' => 'status'])->json('fields.status.'.$property);
        if ((string) $current === $wanted) {
            return null;
        }
        $transition = collect($c['client']->get($c['api_base'].'/rest/api/3/issue/'.$key.'/transitions')->json('transitions', []))
            ->first(fn (array $t) => (string) data_get($t, 'to.'.$property) === $wanted);
        if (! $transition) {
            return "$key was created, but its workflow cannot move straight to the chosen status. Change it from the list.";
        }
        $this->ok($c['client']->post($c['api_base'].'/rest/api/3/issue/'.$key.'/transitions', ['transition' => ['id' => $transition['id']]]), 'set the status');

        return null;
    }

    private function ok(Response $response, string $action): Response
    {
        if (! $response->successful()) {
            // Everything Jira complains about at once, so the user does not fix one field per attempt.
            $detail = implode(' ', [...(array) $response->json('errorMessages'), ...array_values((array) $response->json('errors'))]) ?: $response->status();
            throw new \RuntimeException("Jira could not $action: $detail");
        }

        return $response;
    }

    /** Resolves the selected connection (owned by the signed-in user) and turns Jira failures into a 422. */
    private function call(Request $request, callable $work, int $status = 200): JsonResponse
    {
        $integration = JiraIntegration::where('user_id', auth()->id())->find($request->integer('connection_id'));
        if (! $integration) {
            return $this->errorResponse('Choose a saved Jira connection first.', status: 422);
        }
        try {
            return $this->successResponse($work($this->jira->resolveConnection($integration), $integration), status: $status);
        } catch (\RuntimeException $exception) {
            return $this->errorResponse($exception->getMessage(), status: 422);
        } catch (ConnectionException) {
            return $this->errorResponse('Jira could not be reached. Refresh the list before trying again.', status: 422);
        }
    }
}
