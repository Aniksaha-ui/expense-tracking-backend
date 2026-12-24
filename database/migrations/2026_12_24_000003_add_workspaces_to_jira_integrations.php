<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jira_integrations', function (Blueprint $table) {
            $table->json('workspaces')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('jira_integrations', function (Blueprint $table) {
            $table->dropColumn('workspaces');
        });
    }
};
