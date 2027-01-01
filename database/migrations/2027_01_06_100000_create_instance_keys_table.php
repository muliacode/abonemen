<?php

use App\Support\KeyCustody;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Keys and key checks of the instance, all of them wrapped by the master key or public. An install that already
     * holds data gets its key check and stored platform keys here, so that nothing has to be done by hand (ADR 0030).
     */
    public function up(): void
    {
        Schema::create('instance_keys', function (Blueprint $table) {
            $table->string('name', 64)->primary();
            $table->text('value');
            $table->timestamps();
        });

        app(KeyCustody::class)->adoptExistingInstall();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('instance_keys');
    }
};
