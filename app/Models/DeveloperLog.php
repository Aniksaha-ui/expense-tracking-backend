<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class DeveloperLog extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['logged_at' => 'datetime'];
    }

    public function prunable(): Builder
    {
        return static::where('logged_at', '<', now()->subDays(config('developer_logs.retention_days')));
    }
}
