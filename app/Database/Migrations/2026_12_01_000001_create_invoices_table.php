<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->bigIncrements('id');
            $table->string('invoice_number', 64);
            $table->string('customer_tax_id', 32);
            $table->decimal('amount', 15, 2);
            $table->char('currency', 3)->default('COP');
            $table->dateTime('issued_at');
            $table->enum('status', [
                'pending',
                'queued',
                'processing',
                'signed',
                'failed',
                'dead_letter',
            ])->default('pending');
            $table->unsignedTinyInteger('dispatch_count')->default(0);
            $table->char('claim_token', 36)->nullable();
            $table->char('batch_id', 36)->nullable();
            $table->dateTime('queued_at', 3)->nullable();
            $table->dateTime('processing_started_at', 3)->nullable();
            $table->dateTime('signed_at', 3)->nullable();
            $table->string('last_error', 500)->nullable();
            $table->dateTime('created_at', 3)->useCurrent();
            $table->dateTime('updated_at', 3)->useCurrent()->useCurrentOnUpdate();

            $table->unique('invoice_number', 'uq_invoices_number');
            $table->index(['status', 'id'], 'idx_invoices_status_id');
            $table->index(['status', 'processing_started_at'], 'idx_invoices_status_processing');
            $table->index('batch_id', 'idx_invoices_batch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
