<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;

class EnsureDeveloper
{
    /** Users listed in DEVELOPER_EMAILS, or only the menu manager when that list is empty. */
    public static function allows(?User $user): bool
    {
        $emails = config('developer_logs.emails') ?: [];
        if ($emails === []) {
            return EnsureMenuManager::allows($user);
        }

        return in_array(strtolower(trim($user->email ?? '')), array_map('strtolower', $emails), true);
    }

    public function handle(Request $request, Closure $next)
    {
        return self::allows($request->user('api')) ? $next($request) : ApiResponse::error('Forbidden', [], 403);
    }
}
