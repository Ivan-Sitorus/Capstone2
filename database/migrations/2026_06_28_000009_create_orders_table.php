<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('customer_name')->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('order_code')->unique();
            $table->foreignId('table_id')->nullable()->constrained('cafe_tables')->restrictOnDelete();
            $table->foreignId('cashier_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status');
            $table->string('order_type');
            $table->uuid('receipt_token')->unique();
            $table->integer('qris_resubmit_attempts')->default(0);
            $table->string('qris_status')->nullable();
            $table->unsignedBigInteger('total_amount');
            $table->string('payment_method')->nullable();
            $table->string('payment_proof')->nullable();
            $table->string('rejection_note')->nullable();
            $table->string('qris_note', 255)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('created_at');
            $table->index('cashier_id');
            $table->index('order_type');
            $table->index('payment_method');
            $table->index(['status', 'created_at']);
            $table->index(['status', 'order_type']);
            $table->index(
                ['status', 'order_type', 'created_at'],
                'orders_status_order_type_created_at_index',
            );
            $table->index(
                ['payment_method', 'status', 'created_at'],
                'orders_payment_method_status_created_at_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
