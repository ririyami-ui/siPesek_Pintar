<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('user_profiles', 'gemini_model')) {
            Schema::table('user_profiles', function (Blueprint $table) {
                $table->string('gemini_model')->default('gemini-4-hydrogen')->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('user_profiles', 'gemini_model')) {
            Schema::table('user_profiles', function (Blueprint $table) {
                $table->string('gemini_model')->default('gemini-1.5-flash')->change();
            });
        }
    }
};
