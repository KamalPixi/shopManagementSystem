<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('tax_rate', 7, 4)->nullable();
            $table->uuid('checkout_token')->nullable()->unique();
            $table->unsignedInteger('edit_version')->default(0);
        });
        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('vat_amount', 12, 2)->nullable();
        });
        Schema::table('deposits', function (Blueprint $table) {
            $table->foreignId('applied_sale_id')->nullable()->unique()->constrained('sales')->restrictOnDelete();
        });
        Schema::table('money_movements', function (Blueprint $table) {
            $table->foreignId('deposit_id')->nullable()->constrained('deposits')->restrictOnDelete();
            $table->string('deposit_payment_type', 20)->nullable();
            $table->uuid('posting_token')->nullable()->unique();
            $table->foreignId('product_purchase_id')->nullable()->constrained()->restrictOnDelete();
        });
        Schema::create('product_purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_purchase_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description');
            $table->unsignedInteger('quantity');
            $table->decimal('purchase_price', 12, 2);
        });
        Schema::table('product_purchases', function (Blueprint $table) {
            $table->decimal('total_cost', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_purchases', fn (Blueprint $table) => $table->dropColumn('total_cost'));
        Schema::dropIfExists('product_purchase_items');
        Schema::table('money_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deposit_id');
            $table->dropConstrainedForeignId('product_purchase_id');
            $table->dropUnique(['posting_token']);
            $table->dropColumn(['deposit_payment_type', 'posting_token']);
        });
        Schema::table('deposits', function (Blueprint $table) {
            $table->dropUnique(['applied_sale_id']);
            $table->dropConstrainedForeignId('applied_sale_id');
        });
        Schema::table('sale_items', fn (Blueprint $table) => $table->dropColumn('vat_amount'));
        Schema::table('sales', function (Blueprint $table) {
            $table->dropUnique(['checkout_token']);
            $table->dropColumn(['tax_rate', 'checkout_token', 'edit_version']);
        });
    }
};
