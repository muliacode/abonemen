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
        // A reset link an Instance Admin made for a User, and the audit record of it (ADR 0025). It holds ids, times and a
        // hash of the token, never the token, a password or anything of the User's data. The ids stay when an account goes
        // away: the record is only set loose from it.
        Schema::create('reset_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            // Why a link that was never used stopped working before it expired: "replaced" or "changed".
            $table->string('ended_reason', 20)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'used_at', 'ended_reason']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reset_links');
    }
};
