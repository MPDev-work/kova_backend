<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $indexes = [
        ['table' => 'stores', 'columns' => ['status', 'is_verified', 'name'], 'name' => 'stores_status_verified_name_idx'],
        ['table' => 'categories', 'columns' => ['is_active', 'parent_id', 'order'], 'name' => 'categories_active_parent_order_idx'],
        ['table' => 'promotions', 'columns' => ['is_active', 'store_id', 'start_date', 'end_date'], 'name' => 'promotions_active_store_dates_idx'],
        ['table' => 'shipping_methods', 'columns' => ['store_id', 'is_active'], 'name' => 'shipping_methods_store_active_idx'],
        ['table' => 'cart_items', 'columns' => ['cart_id', 'product_id', 'product_variant_id'], 'name' => 'cart_items_cart_prod_var_idx'],
        ['table' => 'support_ticket_messages', 'columns' => ['ticket_id', 'id'], 'name' => 'ticket_messages_ticket_id_idx'],
        ['table' => 'provinces', 'columns' => ['is_active', 'name'], 'name' => 'provinces_active_name_idx'],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $definition) {
            $tableName = $definition['table'];
            $indexName = $definition['name'];
            $columns = $definition['columns'];

            if (Schema::hasTable($tableName) && ! Schema::hasIndex($tableName, $indexName)) {
                Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName) {
                    $table->index($columns, $indexName);
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $definition) {
            $tableName = $definition['table'];
            $indexName = $definition['name'];

            if (Schema::hasTable($tableName) && Schema::hasIndex($tableName, $indexName)) {
                Schema::table($tableName, function (Blueprint $table) use ($indexName) {
                    $table->dropIndex($indexName);
                });
            }
        }
    }
};
