<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('developer_logs', function (Blueprint $table) {
            $table->id();
            $table->dateTime('logged_at')->index();
            $table->string('level', 20);
            $table->string('source', 150);
            $table->string('trace_id', 64)->nullable()->index();
            $table->string('message', 1000);
            $table->mediumText('details')->nullable();
            $table->index(['level', 'logged_at']);
        });

        // How far each log file has been read, so a line is never stored twice.
        Schema::create('developer_log_files', function (Blueprint $table) {
            $table->string('name', 150)->primary();
            $table->unsignedBigInteger('position');
            $table->char('head_hash', 40);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('developer_log_files');
        Schema::dropIfExists('developer_logs');
    }
};
