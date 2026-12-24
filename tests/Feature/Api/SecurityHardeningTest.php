<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return app(JwtService::class)->createToken($user)['token'];
    }

    public function test_registration_is_refused_when_closed(): void
    {
        config(['auth.registration_enabled' => false]);

        $this->postJson('/api/auth/register', ['name' => 'Eve', 'email' => 'eve@example.com', 'password' => 'password123', 'password_confirmation' => 'password123'])
            ->assertForbidden()->assertJsonPath('msg', 'Registration is closed.');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_repeated_logins_are_blocked(): void
    {
        $login = fn (string $email) => $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'wrong']);
        for ($i = 0; $i < 5; $i++) {
            $login('owner@example.com')->assertUnauthorized();
        }

        $login('OWNER@example.com')->assertTooManyRequests()->assertJsonPath('isExecute', 'failed');
        $login('other@example.com')->assertUnauthorized();
        $this->postJson('/api/auth/login', ['email' => ['x'], 'password' => 'wrong'])->assertUnprocessable();
    }

    public function test_only_the_site_owner_can_use_site_wide_records(): void
    {
        [$owner, $other] = [User::factory()->create(), User::factory()->create()];
        config(['menu.manager_user_id' => $owner->id, 'menu.manager_email' => $owner->email]);
        [$ownerToken, $otherToken] = [$this->tokenFor($owner), $this->tokenFor($other)];
        $paths = ['blogs', 'experiences', 'expriences', 'projects', 'publications', 'testimonials', 'trainings', 'services', 'portfolio-contacts', 'provider-configurations'];

        foreach ($paths as $path) {
            $this->app['auth']->forgetGuards();
            $this->withToken($otherToken)->getJson("/api/$path")->assertForbidden();
        }
        foreach (['blogs', 'testimonials', 'trainings'] as $path) {
            $this->withToken($otherToken)->postJson("/api/$path/1")->assertForbidden();
        }
        $this->withToken($otherToken)->deleteJson('/api/portfolio-contacts/1')->assertForbidden();
        $this->withToken($otherToken)->putJson('/api/provider-configurations')->assertForbidden();

        foreach ($paths as $path) {
            $this->app['auth']->forgetGuards();
            $this->assertNotSame(403, $this->withToken($ownerToken)->getJson("/api/$path")->status(), $path);
        }
    }

    public function test_svg_uploads_are_rejected(): void
    {
        $owner = User::factory()->create();
        config(['menu.manager_user_id' => $owner->id, 'menu.manager_email' => $owner->email]);
        $this->withToken($this->tokenFor($owner));

        foreach (['testimonials', 'trainings', 'achievements'] as $path) {
            $svg = UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
            $this->post("/api/$path", ['image' => $svg], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonStructure(['errors' => ['image']]);
        }
    }
}
