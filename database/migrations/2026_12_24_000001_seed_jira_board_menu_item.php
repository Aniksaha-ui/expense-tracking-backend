<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('users')->pluck('id') as $userId) {
            if (DB::table('menu_items')->where('user_id', $userId)->where('path', '/jira-board')->exists()) {
                continue;
            }
            DB::table('menu_items')->insert([
                'user_id' => $userId,
                'title' => 'Jira Board',
                'path' => '/jira-board',
                'icon' => 'SquareKanban',
                'location' => 'Life',
                'order' => 22,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('menu_items')->where('path', '/jira-board')->delete();
    }
};
