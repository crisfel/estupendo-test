<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispatch_outbox', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->bigIncrements('id');
            $table->unsignedBigInteger('invoice_id');
            $table->char('batch_id', 36);
            $table->enum('status', ['pending', 'published', 'done', 'failed'])->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('available_at', 3)->useCurrent();
            $table->dateTime('published_at', 3)->nullable();
            $table->dateTime('created_at', 3)->useCurrent();
            $table->dateTime('updated_at', 3)->useCurrent()->useCurrentOnUpdate();

            $table->unique('invoice_id', 'uq_outbox_invoice');
            $table->index(['status', 'available_at'], 'idx_outbox_status_available');
            $table->index(['status', 'published_at'], 'idx_outbox_status_published');
            $table->index('batch_id', 'idx_outbox_batch');
            $table->foreign('invoice_id', 'fk_outbox_invoice')
                ->references('id')
                ->on('invoices');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispatch_outbox');
    }
};
