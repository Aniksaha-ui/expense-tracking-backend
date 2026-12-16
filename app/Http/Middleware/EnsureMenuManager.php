<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureMenuManager
{
    /** The single site owner: user id 1 (MENU_MANAGER_USER_ID) whose email matches MENU_MANAGER_EMAIL. */
    public static function allows(?\App\Models\User $user): bool
    {
        $managerEmail = trim((string) config('menu.manager_email'));

        return $user !== null && (int) $user->id === (int) config('menu.manager_user_id', 1) && $managerEmail !== '' && strcasecmp(trim($user->email ?? ''), $managerEmail) === 0;
    }

    public function handle(Request $request, Closure $next)
    {
        if (! self::allows($request->user('api'))) {
            return response()->json(['isExecute' => 'failed', 'data' => [], 'msg' => 'Forbidden'], 403);
        }

        return $next($request);
    }
}
