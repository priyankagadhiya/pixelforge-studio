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
        Schema::table('webhook_events', function (Blueprint $table) {
            // Pixelforge-Delivery-Attempt of the delivery that first stored the event.
            $table->unsignedSmallInteger('delivery_attempt')->nullable()->after('payload');

            // What processing did with the event (WebhookEventOutcome), null until processed.
            $table->string('outcome', 32)->nullable()->index()->after('processed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('webhook_events', function (Blueprint $table) {
            $table->dropIndex(['outcome']);
            $table->dropColumn(['delivery_attempt', 'outcome']);
        });
    }
};
