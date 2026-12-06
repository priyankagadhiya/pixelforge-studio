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
        Schema::table('generations', function (Blueprint $table) {
            $table->renameColumn('provider_cost', 'provider_cost_nanodollars');
            $table->renameColumn('customer_charge', 'charge_nanodollars');
        });

        Schema::table('generations', function (Blueprint $table) {
            // All nanodollars. Provider cost is also set for an unbilled loss; the rest only when charged.
            $table->unsignedBigInteger('markup_nanodollars')->nullable()->after('provider_cost_nanodollars');

            // Written in the same conditional update as the amounts, which only matches while
            // charged_at is null, so a generation can be charged once at most.
            $table->timestamp('charged_at')->nullable()->after('charge_nanodollars');

            // Set when the cost could not be worked out; the generation is then left unbilled
            // (not free) until someone looks at it.
            $table->timestamp('pricing_failed_at')->nullable()->index()->after('charged_at');
            $table->string('pricing_error')->nullable()->after('pricing_failed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('generations', function (Blueprint $table) {
            $table->dropIndex(['pricing_failed_at']);
            $table->dropColumn(['markup_nanodollars', 'charged_at', 'pricing_failed_at', 'pricing_error']);
        });

        Schema::table('generations', function (Blueprint $table) {
            $table->renameColumn('provider_cost_nanodollars', 'provider_cost');
            $table->renameColumn('charge_nanodollars', 'customer_charge');
        });
    }
};
