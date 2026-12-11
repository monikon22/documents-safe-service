<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('original_name', 255);
            $table->string('storage_path', 255)->unique();
            $table->string('extension', 8);
            $table->string('mime_type', 127);
            $table->unsignedBigInteger('size_bytes');
            $table->timestamp('uploaded_at', 6);
            $table->timestamp('expires_at', 6);
            // Logical deletion claim: set by exactly one winner.
            $table->timestamp('deleted_at', 6)->nullable();
            $table->string('deletion_reason', 16)->nullable();
            // Physical file removed (or confirmed missing).
            $table->timestamp('purged_at', 6)->nullable();
            $table->timestamps(6);

            // Active lookup and expiry scan.
            $table->index(['deleted_at', 'expires_at']);
            // Reconciliation of claimed but not yet purged rows.
            $table->index(['deleted_at', 'purged_at']);
            // Listing order.
            $table->index('uploaded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
