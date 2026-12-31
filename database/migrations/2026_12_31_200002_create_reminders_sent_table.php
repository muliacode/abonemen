<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * What Reminders have gone out, so that none goes out twice (ADR 0018). One row is one Reminder: a Subscription,
     * what it was about, the day that event falls on and the User it went to. The unique key is the claim a send makes
     * before it sends, so two runs at once cannot both send it.
     *
     * Only ids, a kind and a date: nothing a person wrote, nothing protected, and never the message.
     */
    public function up(): void
    {
        Schema::create('reminders_sent', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->date('event_date');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('sent_at')->useCurrent();

            $table->unique(['subscription_id', 'kind', 'event_date', 'user_id'], 'reminders_sent_unique');
            $table->index('event_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reminders_sent');
    }
};
