<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_keys', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            // `fs_live_` or `fs_test_`, and the key's last four characters, to recognise a key
            // without storing it. Only a SHA-256 hash of the whole key is kept.
            $table->string('prefix', 16);
            $table->string('hint', 4);
            $table->char('token_hash', 64)->unique();
            $table->json('scopes')->nullable();
            $table->string('version')->nullable();
            $table->string('rate_limit_tier')->nullable();
            $table->nullableMorphs('owner');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_keys');
    }
};
