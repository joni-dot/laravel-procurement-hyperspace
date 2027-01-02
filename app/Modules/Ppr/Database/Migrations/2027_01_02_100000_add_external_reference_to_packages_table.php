<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The number another system, such as an ERP, knows the package by. Unique in the project, so a package that system
 * sends twice is added once; packages without one don't count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->string('external_reference', 100)->nullable();
            $table->unique(['project_id', 'external_reference'], 'packages_external_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('external_reference');
        });
    }
};
