<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Who a Restricted Subscription is shared with besides Owners, Editors and its Holder: one row is one User, or one whole
     * role by name. Deleting the Subscription, the Household or the User removes the row.
     */
    public function up(): void
    {
        Schema::create('subscription_visibility_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            // The name of a default role ("viewer", "contributor"); the row is either a User or a role, never both.
            $table->string('role')->nullable();
            $table->timestamps();

            $table->unique(['subscription_id', 'user_id']);
            $table->unique(['subscription_id', 'role']);
            $table->index('user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscription_visibility_grants');
    }
};
