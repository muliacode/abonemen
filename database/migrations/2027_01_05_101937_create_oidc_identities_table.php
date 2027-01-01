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
        Schema::create('oidc_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Keyed fingerprints (blind index key), never the issuer address or the provider's subject itself. The subject is a
            // stable pseudonym for a person at the provider, so a database dump must not reveal it.
            $table->string('provider_index', 64);
            $table->string('subject_index', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            // One identity per provider for a User: another one at the same provider is a different person's.
            $table->unique(['user_id', 'provider_index']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oidc_identities');
    }
};
