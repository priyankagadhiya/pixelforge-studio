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
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();

            // grant, purchase, hold, hold_release, charge
            $table->string('type', 16);

            // Signed nanodollars: grant and purchase add, charge subtracts; a hold is
            // negative and its release positive, so the sum of everything is "available".
            $table->bigInteger('amount_nanodollars');

            $table->foreignId('generation_id')->nullable()->constrained()->restrictOnDelete();

            // Makes a grant or purchase safe to repeat. Null for entries that need no such key.
            $table->string('reference', 80)->nullable()->unique();

            $table->timestamp('created_at')->useCurrent();

            // A generation is held, released and charged at most once. Grants and
            // purchases have no generation, and NULLs never collide in a unique key.
            $table->unique(['generation_id', 'type']);
            $table->index(['user_id', 'id']);
            $table->index(['user_id', 'type', 'created_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            // Written only by App\Billing\Ledger, in the same transaction as the entry.
            // balance: grants + purchases - charges (negative when a charge overran the estimate).
            // held: what open holds reserve. Available credit is balance - held.
            $table->bigInteger('balance_nanodollars')->default(0);
            $table->unsignedBigInteger('held_nanodollars')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['balance_nanodollars', 'held_nanodollars']);
        });

        Schema::dropIfExists('ledger_entries');
    }
};
