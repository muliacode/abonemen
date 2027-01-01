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
        // One logo for a Subscription. The picture lives here, not on disk, so that it is protected like everything else (ADR 0005).
        Schema::create('subscription_logos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->unique()->constrained()->cascadeOnDelete();
            // The re-encoded picture, stored protected with the Household's key (ADR 0005). Long: a picture is much bigger than a name.
            $table->longText('image');
            // Where it came from: "upload" or "website". Only for the Household's own information.
            $table->string('source', 10);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscription_logos');
    }
};
