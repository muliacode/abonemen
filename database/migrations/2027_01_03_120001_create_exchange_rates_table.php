<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The dated exchange rates an Instance Admin switched on (ADR 0023): one row is what one unit of the base currency was
     * worth in the quote currency on the day the rate was published. They belong to the platform, not to a Household, and
     * carry no Household data, so nothing here is protected. The rate is kept as plain decimal text, so it is never
     * rounded as a float.
     *
     * A published rate never changes, so a row is only ever added, and the unique key makes fetching the same day again harmless.
     * Days nothing is published for (weekends, holidays) have no row: the latest rate on or before a day is the one for it.
     */
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->char('base', 3);
            $table->char('quote', 3);
            $table->date('rate_date');
            $table->string('rate', 32);

            $table->unique(['base', 'quote', 'rate_date']);
            $table->index(['quote', 'rate_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
