<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('shipping_zones');
        Schema::dropIfExists('store_members');
        Schema::dropIfExists('store_settings');

        if (Schema::hasTable('disputes') && Schema::hasColumn('disputes', 'store_statement')) {
            Schema::table('disputes', function (Blueprint $table) {
                $table->dropColumn('store_statement');
            });
        }

        if (Schema::hasTable('payouts') && Schema::hasColumn('payouts', 'processed_by')) {
            Schema::table('payouts', function (Blueprint $table) {
                $table->dropForeign(['processed_by']);
                $table->dropColumn('processed_by');
            });
        }

        if (Schema::hasTable('refunds') && Schema::hasColumn('refunds', 'store_response')) {
            Schema::table('refunds', function (Blueprint $table) {
                $table->dropColumn('store_response');
            });
        }

        if (Schema::hasTable('store_applications') && Schema::hasColumn('store_applications', 'store_banner')) {
            Schema::table('store_applications', function (Blueprint $table) {
                $table->dropColumn('store_banner');
            });
        }

        if (Schema::hasTable('stores') && Schema::hasColumn('stores', 'operating_hours')) {
            Schema::table('stores', function (Blueprint $table) {
                $table->dropColumn('operating_hours');
            });
        }

        if (Schema::hasTable('shipping_rates')) {
            $dropCols = array_values(array_filter(
                ['district', 'commune', 'postal_code'],
                fn (string $col) => Schema::hasColumn('shipping_rates', $col)
            ));
            if (! empty($dropCols)) {
                Schema::table('shipping_rates', function (Blueprint $table) use ($dropCols) {
                    $table->dropColumn($dropCols);
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('shipping_rates')) {
            Schema::table('shipping_rates', function (Blueprint $table) {
                if (! Schema::hasColumn('shipping_rates', 'district')) {
                    $table->string('district')->nullable()->after('province');
                }
                if (! Schema::hasColumn('shipping_rates', 'commune')) {
                    $table->string('commune')->nullable()->after('district');
                }
                if (! Schema::hasColumn('shipping_rates', 'postal_code')) {
                    $table->string('postal_code')->nullable()->after('commune');
                }
            });
        }

        if (Schema::hasTable('stores') && ! Schema::hasColumn('stores', 'operating_hours')) {
            Schema::table('stores', function (Blueprint $table) {
                $table->json('operating_hours')->nullable()->after('social_links');
            });
        }

        if (Schema::hasTable('store_applications') && ! Schema::hasColumn('store_applications', 'store_banner')) {
            Schema::table('store_applications', function (Blueprint $table) {
                $table->string('store_banner')->nullable()->after('store_logo');
            });
        }

        if (Schema::hasTable('refunds') && ! Schema::hasColumn('refunds', 'store_response')) {
            Schema::table('refunds', function (Blueprint $table) {
                $table->text('store_response')->nullable()->after('status');
            });
        }

        if (Schema::hasTable('payouts') && ! Schema::hasColumn('payouts', 'processed_by')) {
            Schema::table('payouts', function (Blueprint $table) {
                $table->foreignId('processed_by')->nullable()->after('payout_details')->constrained('users')->nullOnDelete();
            });
        }

        if (Schema::hasTable('disputes') && ! Schema::hasColumn('disputes', 'store_statement')) {
            Schema::table('disputes', function (Blueprint $table) {
                $table->text('store_statement')->nullable()->after('customer_statement');
            });
        }

        if (! Schema::hasTable('store_settings')) {
            Schema::create('store_settings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
                $table->string('key')->index();
                $table->longText('value')->nullable();
                $table->timestamps();

                $table->unique(['store_id', 'key']);
            });
        }

        if (! Schema::hasTable('store_members')) {
            Schema::create('store_members', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('role')->default('staff');
                $table->json('permissions')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['store_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('shipping_zones')) {
            Schema::create('shipping_zones', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->nullable()->constrained('stores')->cascadeOnDelete();
                $table->string('name');
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }
    }
};
