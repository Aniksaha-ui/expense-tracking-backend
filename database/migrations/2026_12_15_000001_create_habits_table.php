<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('habits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 160);
            $t->string('frequency', 10)->default('daily');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('habit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('habit_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('log_date');
            $t->boolean('completed')->default(true);
            $t->timestamps();
            $t->unique(['habit_id', 'log_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('habit_logs');
        Schema::dropIfExists('habits');
    }
};
