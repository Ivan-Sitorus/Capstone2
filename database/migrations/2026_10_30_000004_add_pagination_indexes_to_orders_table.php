<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Indeks pendukung daftar berhalaman: pesanan aktif memfilter status,
     * order_type, lalu mengurutkan created_at; piutang memfilter
     * payment_method + status sebelum created_at.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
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
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_status_order_type_created_at_index');
            $table->dropIndex('orders_payment_method_status_created_at_index');
        });
    }
};
