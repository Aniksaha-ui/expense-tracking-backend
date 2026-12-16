<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private array $paths = ['/daily-briefing', '/tasks-habits', '/document-vault'];

    public function up(): void
    {
        $items = [
            ['title' => 'Daily Briefing', 'path' => '/daily-briefing', 'icon' => 'Sunrise', 'order' => 19],
            ['title' => 'Tasks & Habits', 'path' => '/tasks-habits', 'icon' => 'ListChecks', 'order' => 20],
            ['title' => 'Document Vault', 'path' => '/document-vault', 'icon' => 'ShieldCheck', 'order' => 21],
        ];

        foreach (DB::table('users')->pluck('id') as $userId) {
            foreach ($items as $item) {
                if (DB::table('menu_items')->where('user_id', $userId)->where('path', $item['path'])->exists()) {
                    continue;
                }
                DB::table('menu_items')->insert(array_merge($item, [
                    'user_id' => $userId,
                    'location' => 'Life', // matches config/menu.php and the sidebar group
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
            }
        }
    }

    public function down(): void
    {
        DB::table('menu_items')->whereIn('path', $this->paths)->delete();
    }
};
