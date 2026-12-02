<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Propiedad lógica del worker de contingencia de FastAPI. Laravel no escribe
 * esta tabla; solo la consulta invoices:verify para informar pendientes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contingency_invoices', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->bigIncrements('id');
            $table->unsignedBigInteger('invoice_id');
            $table->char('batch_id', 36);
            $table->json('payload_json');
            $table->enum('status', ['pending', 'processing', 'done', 'failed'])->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at', 3)->useCurrent();
            $table->string('last_error', 500)->nullable();
            $table->dateTime('created_at', 3)->useCurrent();
            $table->dateTime('updated_at', 3)->useCurrent()->useCurrentOnUpdate();

            $table->unique('invoice_id', 'uq_contingency_invoice');
            $table->index(['status', 'next_attempt_at'], 'idx_contingency_status_next');
            $table->index('batch_id', 'idx_contingency_batch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contingency_invoices');
    }
};
