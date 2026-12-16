<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vault_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('file_manager_file_id')->nullable()->constrained('file_manager_files')->nullOnDelete();
            $t->string('name', 160);
            $t->string('type', 40)->default('other');
            $t->string('document_number', 100)->nullable();
            $t->date('issued_date')->nullable();
            $t->date('expiry_date')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'expiry_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vault_documents');
    }
};
