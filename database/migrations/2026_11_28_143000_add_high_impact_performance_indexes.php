<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add lean, high-ROI composite indexes for high-traffic marketplace queries.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['user_id', 'parent_id', 'deleted_at', 'created_at'], 'orders_user_parent_deleted_created_idx');
            $table->index(['store_id', 'status', 'created_at'], 'orders_store_status_created_idx');
            $table->index(['parent_id', 'payment_status', 'created_at'], 'orders_parent_payment_created_idx');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->index(['status', 'deleted_at', 'category_id', 'id'], 'products_status_del_cat_id_idx');
            $table->index(['status', 'deleted_at', 'store_id', 'id'], 'products_status_del_store_id_idx');
            $table->index(['store_id', 'status', 'created_at'], 'products_store_status_created_idx');
        });

        Schema::table('product_images', function (Blueprint $table) {
            $table->index(['product_id', 'is_primary', 'id'], 'product_images_prod_primary_id_idx');
            $table->index(['product_id', 'sort_order'], 'product_images_prod_sort_idx');
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->index(['product_id', 'status', 'rating'], 'reviews_prod_status_rating_idx');
            $table->index(['product_id', 'status', 'created_at'], 'reviews_prod_status_created_idx');
            $table->index(['store_id', 'created_at'], 'reviews_store_created_idx');
        });

        Schema::table('user_notifications', function (Blueprint $table) {
            $table->index(['user_id', 'created_at'], 'user_notifications_user_created_idx');
        });

        Schema::table('support_tickets', function (Blueprint $table) {
            $table->index(['user_id', 'customer_deleted_at', 'updated_at'], 'support_tickets_user_del_updated_idx');
            $table->index(['store_id', 'staff_deleted_at', 'updated_at'], 'support_tickets_store_del_updated_idx');
        });

        Schema::table('bakong_transactions', function (Blueprint $table) {
            $table->index(['store_id', 'payment_status', 'created_at'], 'bakong_tx_store_status_created_idx');
            $table->index(['payment_status', 'created_at'], 'bakong_tx_status_created_idx');
        });

        Schema::table('commissions', function (Blueprint $table) {
            $table->index(['store_id', 'created_at'], 'commissions_store_created_idx');
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->index('created_at', 'audit_logs_created_idx');
            $table->index(['store_id', 'created_at'], 'audit_logs_store_created_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_user_parent_deleted_created_idx');
            $table->dropIndex('orders_store_status_created_idx');
            $table->dropIndex('orders_parent_payment_created_idx');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_status_del_cat_id_idx');
            $table->dropIndex('products_status_del_store_id_idx');
            $table->dropIndex('products_store_status_created_idx');
        });

        Schema::table('product_images', function (Blueprint $table) {
            $table->dropIndex('product_images_prod_primary_id_idx');
            $table->dropIndex('product_images_prod_sort_idx');
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropIndex('reviews_prod_status_rating_idx');
            $table->dropIndex('reviews_prod_status_created_idx');
            $table->dropIndex('reviews_store_created_idx');
        });

        Schema::table('user_notifications', function (Blueprint $table) {
            $table->dropIndex('user_notifications_user_created_idx');
        });

        Schema::table('support_tickets', function (Blueprint $table) {
            $table->dropIndex('support_tickets_user_del_updated_idx');
            $table->dropIndex('support_tickets_store_del_updated_idx');
        });

        Schema::table('bakong_transactions', function (Blueprint $table) {
            $table->dropIndex('bakong_tx_store_status_created_idx');
            $table->dropIndex('bakong_tx_status_created_idx');
        });

        Schema::table('commissions', function (Blueprint $table) {
            $table->dropIndex('commissions_store_created_idx');
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex('audit_logs_created_idx');
            $table->dropIndex('audit_logs_store_created_idx');
        });
    }
};
