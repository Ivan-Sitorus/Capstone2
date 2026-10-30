<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_payments', function (Blueprint $table) {
            $table->foreignId('cashier_id')
                ->nullable()
                ->after('payment_method')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('note')->nullable()->after('cashier_id');
            $table->timestamp('voided_at')->nullable()->after('note');

            $table->index(['order_id', 'voided_at']);
        });
    }

    public function down(): void
    {
        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropIndex(['order_id', 'voided_at']);
            $table->dropConstrainedForeignId('cashier_id');
            $table->dropColumn(['note', 'voided_at']);
        });
    }
};
