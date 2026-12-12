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
        // Only the default for new rows; existing generations keep the quality they were made with.
        Schema::table('generations', function (Blueprint $table) {
            $table->string('quality', 16)->default('low')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('generations', function (Blueprint $table) {
            $table->string('quality', 16)->default('medium')->change();
        });
    }
};
