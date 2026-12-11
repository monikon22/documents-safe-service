<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Transactional outbox: one row per logically deleted document.
     */
    public function up(): void
    {
        Schema::create('document_deletion_events', function (Blueprint $table) {
            // ULID, doubles as the event id.
            $table->ulid('id')->primary();
            // Unique: at most one deletion event per document.
            $table->char('document_id', 26)->unique();
            $table->json('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at', 6)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('published_at', 6)->nullable();
            $table->timestamps(6);

            // Relay scan: unpublished rows that are due.
            $table->index(['published_at', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_deletion_events');
    }
};
