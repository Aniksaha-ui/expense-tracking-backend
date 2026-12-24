<?php

namespace App\Repository\Services\Menu;

use App\Http\Middleware\EnsureDeveloper;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class MenuPermissionService
{
    public function forUser(User $user)
    {
        $role = $user->role;

        $items = DB::table('menu_items')->orderBy('order')->orderBy('id')->get()
            ->filter(function ($item) use ($user, $role) {
                $roles = json_decode($item->roles ?? '[]', true);

                return (int) $item->user_id === (int) $user->id
                    || (is_string($role) && $role !== '' && is_array($roles) && in_array($role, $roles, true));
            })->values();

        // Not a menu_items row, so access can only come from the configuration.
        if (EnsureDeveloper::allows($user)) {
            $items->push((object) ['id' => 0, 'user_id' => $user->id, 'title' => 'Developer Logs', 'path' => '/developer-logs', 'icon' => 'ScrollText', 'location' => 'Developer', 'order' => 100, 'roles' => null]);
        }

        return $items;
    }
}
