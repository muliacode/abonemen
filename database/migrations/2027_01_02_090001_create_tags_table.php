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
        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            // A free label such as "Family", stored protected with the Household's key (ADR 0005).
            $table->text('name');
            $table->timestamps();
        });

        // Which Tags a Subscription has. Deleting either side only removes the link: a Tag deleted leaves its
        // Subscriptions as they were, and a Subscription deleted leaves its Tags for others.
        Schema::create('subscription_tag', function (Blueprint $table) {
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();

            $table->primary(['subscription_id', 'tag_id']);
            $table->index('tag_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscription_tag');
        Schema::dropIfExists('tags');
    }
};
