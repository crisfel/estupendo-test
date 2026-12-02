<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Propiedad lógica de FastAPI. Sin FK a invoices para mantener el
 * desacoplamiento: Laravel solo reconcilia por invoice_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signature_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->unsignedBigInteger('invoice_id');
            $table->char('batch_id', 36);
            $table->enum('status', ['processing', 'signed', 'failed', 'contingency'])->default('processing');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->char('lock_token', 36)->nullable();
            $table->dateTime('locked_until', 3)->nullable();
            $table->string('signature', 255)->nullable();
            $table->string('provider_reference', 128)->nullable();
            $table->string('last_error', 500)->nullable();
            $table->dateTime('signed_at', 3)->nullable();
            $table->dateTime('created_at', 3)->useCurrent();
            $table->dateTime('updated_at', 3)->useCurrent()->useCurrentOnUpdate();

            $table->primary('invoice_id');
            $table->index(['status', 'locked_until'], 'idx_signature_status_locked');
            $table->index('batch_id', 'idx_signature_batch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signature_requests');
    }
};
