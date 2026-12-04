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
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 64)->unique();
            $table->string('type', 64);
            $table->foreignId('generation_id')->nullable()->constrained()->nullOnDelete();

            // Kept even when no local generation matches yet: a webhook can arrive
            // before the create request has returned the Pixelforge id.
            $table->string('pixelforge_generation_id', 64)->nullable()->index();

            // The request body byte for byte, so the signature can be checked again later.
            $table->longText('payload');

            $table->timestamp('received_at')->useCurrent();
            $table->timestamp('processed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
