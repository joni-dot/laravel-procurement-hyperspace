<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A person's own choice of the columns a list table shows. It is the same in every company,
        // so there is no company_id: the rows hold no company data, only column names.
        Schema::create('user_table_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('table_key', 60);
            $table->jsonb('hidden_columns');
            $table->timestamps();
            $table->unique(['user_id', 'table_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_table_settings');
    }
};
