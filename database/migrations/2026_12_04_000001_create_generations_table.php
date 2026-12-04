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
        Schema::create('generations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->string('pixelforge_id', 64)->nullable()->unique();
            $table->string('status', 20)->default('queued')->index();

            $table->text('prompt');
            $table->string('size', 16)->default('1024x1024');
            $table->string('quality', 16)->default('medium');
            $table->json('reference_images');
            $table->json('metadata');

            // Token usage as reported by Pixelforge, null until the generation succeeds.
            $table->unsignedInteger('input_text_tokens')->nullable();
            $table->unsignedInteger('input_image_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();
            $table->unsignedInteger('total_tokens')->nullable();

            // Billing rates in nanodollars per 1M tokens, null until submitted.
            $table->unsignedBigInteger('input_text_rate')->nullable();
            $table->unsignedBigInteger('input_image_rate')->nullable();
            $table->unsignedBigInteger('output_rate')->nullable();
            $table->unsignedBigInteger('reasoning_rate')->nullable();

            // Nanodollars, null until charged.
            $table->unsignedBigInteger('provider_cost')->nullable();
            $table->unsignedBigInteger('customer_charge')->nullable();

            // error.code and error.message from Pixelforge, or our own when we fail it first.
            $table->string('failure_code', 64)->nullable();
            $table->text('failure_message')->nullable();

            // image_url is Pixelforge's temporary signed link, used only to copy the PNG
            // into our storage; image_path is that permanent copy.
            $table->string('image_path')->nullable();
            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();

            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
