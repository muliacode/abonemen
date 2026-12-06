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
        Schema::create('invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            // Stored protected with the Household's key.
            $table->text('email');
            // Only a hash of the link's token is kept, so a database dump cannot be used to join a Household.
            $table->string('token_hash', 64)->unique();
            $table->string('role');
            // The unlinked Member the person becomes, or none for a new one. Removing the Member removes its Invites.
            $table->foreignId('member_id')->nullable()->constrained()->cascadeOnDelete();
            // Who invited them, as shown in the email. An Invite outlives its inviter.
            $table->foreignId('invited_by_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invites');
    }
};
