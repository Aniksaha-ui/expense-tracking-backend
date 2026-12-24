<?php

namespace Tests\Feature\Api;

use App\Models\DeveloperLog;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
class DeveloperLogTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/developer-logs-'.uniqid();
        File::makeDirectory($this->dir);
        config(['developer_logs.path' => $this->dir, 'developer_logs.emails' => ['Dev@example.com']]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function line(string $text, string $level = 'INFO', int $daysAgo = 0): string
    {
        return '['.now()->subDays($daysAgo)->format('Y-m-d H:i:s')."] local.$level: $text\n";
    }

    private function import(): void
    {
        $this->artisan('developer-logs:import')->assertSuccessful();
    }

    public function test_each_entry_is_stored_once_with_its_stack_trace(): void
    {
        $file = $this->dir.'/laravel.log';
        File::put($file, $this->line('Boom {"trace_id":"abcd-1234-efgh","exception":"[object] (App\\\\Oops)', 'ERROR')."[stacktrace]\n#0 /app/a.php(1)\n\"} \n".$this->line('too old', 'INFO', 30));
        $this->import();
        $this->import();

        $log = DeveloperLog::sole();
        $this->assertSame(['error', 'laravel.log', 'Boom', 'abcd-1234-efgh'], [$log->level, $log->source, $log->message, $log->trace_id]);
        $this->assertStringContainsString('#0 /app/a.php(1)', $log->details);

        // A half-written entry waits until it is complete, and the entry before it is not lost.
        File::append($file, $this->line('middle').'['.now()->format('Y-m-d H:i:s').'] local.INFO: seco');
        $this->import();
        $this->assertLessThanOrEqual(2, DeveloperLog::count());
        File::append($file, "nd\n");
        $this->import();
        $this->assertSame(['Boom', 'middle', 'second'], DeveloperLog::orderBy('id')->pluck('message')->all());

        // An emptied file is read again from the start, even when it has already grown past the old position.
        File::put($file, $this->line(str_repeat('n', 900)));
        $this->import();
        $this->assertSame(4, DeveloperLog::count());
    }

    public function test_large_files_are_stored_completely(): void
    {
        File::put($this->dir.'/api-trace.log', implode('', array_map(fn ($i) => $this->line("entry $i"), range(1, 650))));
        $this->import();
        $this->import();

        $this->assertSame(650, DeveloperLog::count());
        $this->assertSame(650, DeveloperLog::distinct()->count('message'));
    }

    public function test_broken_and_very_long_text_is_stored(): void
    {
        File::put($this->dir.'/laravel.log', $this->line("bad \xff & &amp; <b>").$this->line(str_repeat('অ', 1200).' {"x":"'.str_repeat('অ', 30000).'"}'));
        $this->import();

        [$broken, $long] = DeveloperLog::orderBy('id')->get();
        $this->assertSame("bad \u{FFFD} & &amp; <b>", $broken->message);
        $this->assertSame(str_repeat('অ', 1000), $long->message);
        $this->assertTrue(mb_check_encoding($long->details, 'UTF-8'));
    }

    public function test_old_entries_are_deleted_by_the_prune_job(): void
    {
        foreach ([13, 15] as $days) {
            DeveloperLog::insert(['logged_at' => now()->subDays($days), 'level' => 'info', 'source' => 'a.log', 'message' => "$days"]);
        }
        $this->artisan('model:prune', ['--model' => [DeveloperLog::class]])->assertSuccessful();
        $this->assertSame(['13'], DeveloperLog::pluck('message')->all());
        $this->artisan('schedule:list')->expectsOutputToContain('developer-logs:import')->assertSuccessful();
    }

    public function test_only_configured_users_can_see_logs(): void
    {
        DeveloperLog::insert([
            ['logged_at' => now(), 'level' => 'error', 'source' => 'a.log', 'message' => 'Broken 100%', 'details' => 'App\Models\Bill', 'trace_id' => 'trace-0001'],
            ['logged_at' => now(), 'level' => 'info', 'source' => 'a.log', 'message' => 'Fine', 'details' => null, 'trace_id' => null],
        ]);
        $this->getJson('/api/developer-logs')->assertUnauthorized();

        $this->withToken(app(JwtService::class)->createToken(User::factory()->create(['email' => 'user@example.com']))['token']);
        $this->getJson('/api/developer-logs')->assertForbidden();
        $this->getJson('/api/developer-logs/1')->assertForbidden();
        $this->assertNotContains('/developer-logs', $this->getJson('/api/my-menu-items')->json('data.*.path'));

        $this->app['auth']->forgetGuards();
        $this->withToken(app(JwtService::class)->createToken(User::factory()->create(['email' => 'dev@example.com']))['token']);
        $this->assertContains('/developer-logs', $this->getJson('/api/my-menu-items')->json('data.*.path'));
        $this->getJson('/api/developer-logs')->assertOk()->assertJsonPath('data.total', 2)->assertJsonMissingPath('data.data.0.details');
        foreach (['level=error', 'search=100%25', 'search=trace-0001', 'search='.urlencode('App\Models')] as $query) {
            $this->getJson("/api/developer-logs?$query")->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.message', 'Broken 100%');
        }
        $this->getJson('/api/developer-logs/1')->assertOk()->assertJsonPath('data.details', 'App\Models\Bill');
        $this->getJson('/api/developer-logs/99')->assertNotFound();
        $this->getJson('/api/developer-logs?level=x')->assertUnprocessable();
    }
}
