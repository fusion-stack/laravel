<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per client, version and day (UTC) the client used the version.
        Schema::create('api_version_usage', function (Blueprint $table): void {
            $table->id();
            $table->string('client_id');
            $table->string('version');
            $table->date('date');
            $table->timestamp('created_at')->nullable();
            $table->unique(['client_id', 'version', 'date']);
            $table->index(['version', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_version_usage');
    }
};
