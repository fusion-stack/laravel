<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_endpoints', function (Blueprint $table): void {
            $table->id();
            $table->string('url', 2048);
            $table->string('description')->nullable();
            // Encrypted with the application key: it signs every delivery, so it must be readable.
            $table->text('secret');
            // Event types, with patterns such as `order.*`; `*` for every event.
            $table->json('events');
            $table->string('version')->nullable();
            $table->boolean('active')->default(true);
            // Deliveries that ran out of retries since the last success. Disables the endpoint at
            // `api.webhooks.disable_after`.
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('disabled_at')->nullable();
            $table->nullableMorphs('owner');
            $table->timestamps();
        });

        // One row per event and endpoint. The payload is kept in the latest version's shape and
        // transformed to the endpoint's version when it is sent.
        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id');
            $table->string('event_type');
            $table->foreignId('webhook_endpoint_id')->constrained()->cascadeOnDelete();
            $table->json('payload');
            $table->string('status')->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['event_id', 'webhook_endpoint_id']);
            $table->index(['webhook_endpoint_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_endpoints');
    }
};
