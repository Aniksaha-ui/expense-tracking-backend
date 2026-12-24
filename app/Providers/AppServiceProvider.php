<?php

namespace App\Providers;

use App\Contracts\AiAnalysisProvider;
use App\Services\AiProviders\ClaudeAiAnalysisProvider;
use App\Services\AiProviders\OpenAiAnalysisProvider;
use App\Services\JwtService;
use App\Support\ApiResponse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(AiAnalysisProvider::class, function (): AiAnalysisProvider {
            $config = config('services.financial_overview_ai');
            $provider = $config['provider'] ?? 'openai';

            if ($provider === 'claude') {
                return new ClaudeAiAnalysisProvider(
                    apiKey: trim((string) ($config['claude_api_key'] ?? '')),
                    model: (string) ($config['claude_model'] ?? 'claude-haiku-4-5'),
                );
            }

            return new OpenAiAnalysisProvider(
                apiKey: trim((string) ($config['api_key'] ?? '')),
                model: (string) ($config['model'] ?? 'gpt-4o-mini'),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        JsonResource::withoutWrapping();

        Auth::viaRequest('jwt', function (Request $request) {
            return app(JwtService::class)->authenticate($request);
        });

        RateLimiter::for('login', function (Request $request) {
            $email = is_string($request->input('email')) ? Str::lower(trim($request->input('email'))) : '';
            $blocked = fn (Request $request, array $headers) => ApiResponse::error('Too many login attempts. Please wait a minute and try again.', [], 429)->withHeaders($headers);

            return [
                Limit::perMinute(5)->by('login-email:'.sha1($email).'|'.$request->ip())->response($blocked),
                Limit::perMinute(20)->by('login-ip:'.$request->ip())->response($blocked),
            ];
        });
    }
}
