<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('erp_materials', function (Blueprint $t) {
            if (! Schema::hasColumn('erp_materials', 'purchase_unit')) {
                $t->string('purchase_unit', 40)->nullable()->after('unit');
            }
            if (! Schema::hasColumn('erp_materials', 'purchase_conversion')) {
                $t->unsignedBigInteger('purchase_conversion')->nullable()->after('purchase_unit');
            }
        });

        Schema::table('products', function (Blueprint $t) {
            if (! Schema::hasColumn('products', 'channel_prices')) {
                $t->json('channel_prices')->nullable()->after('retail_price');
            }
        });

        Schema::table('product_recipes', function (Blueprint $t) {
            if (! Schema::hasColumn('product_recipes', 'mix_match')) {
                $t->boolean('mix_match')->default(false)->after('portion_equivalent');
            }
            if (! Schema::hasColumn('product_recipes', 'mix_total_pieces')) {
                $t->unsignedInteger('mix_total_pieces')->nullable()->after('mix_match');
            }
            if (! Schema::hasColumn('product_recipes', 'allowed_product_ids')) {
                $t->json('allowed_product_ids')->nullable()->after('mix_total_pieces');
            }
        });

        foreach (['sale_intents', 'sales'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (! Schema::hasColumn($table, 'channel')) {
                    $t->string('channel', 30)->default('direct');
                }
                if (! Schema::hasColumn($table, 'platform_commission_bps')) {
                    $t->unsignedInteger('platform_commission_bps')->default(0);
                }
                if (! Schema::hasColumn($table, 'platform_commission_amount')) {
                    $t->unsignedBigInteger('platform_commission_amount')->default(0);
                }
                if (! Schema::hasColumn($table, 'net_settlement_amount')) {
                    $t->unsignedBigInteger('net_settlement_amount')->nullable();
                }
                if (! Schema::hasColumn($table, 'payments')) {
                    $t->json('payments')->nullable();
                }
                if (! Schema::hasColumn($table, 'modifiers_total')) {
                    $t->unsignedBigInteger('modifiers_total')->default(0);
                }
            });
        }

        Schema::table('sale_lines', function (Blueprint $t) {
            if (! Schema::hasColumn('sale_lines', 'modifiers')) {
                $t->json('modifiers')->nullable();
            }
            if (! Schema::hasColumn('sale_lines', 'modifiers_total')) {
                $t->unsignedBigInteger('modifiers_total')->default(0);
            }
            if (! Schema::hasColumn('sale_lines', 'item_note')) {
                $t->string('item_note', 255)->nullable();
            }
        });

        Schema::table('consumable_items', function (Blueprint $t) {
            if (! Schema::hasColumn('consumable_items', 'unit_cost')) {
                $t->unsignedBigInteger('unit_cost')->default(0)->after('unit');
            }
        });

        Schema::table('consumable_rules', function (Blueprint $t) {
            if (! Schema::hasColumn('consumable_rules', 'product_id')) {
                $t->char('product_id', 26)->nullable()->after('consumable_item_id');
            }
        });

        if (! Schema::hasTable('product_modifiers')) {
            Schema::create('product_modifiers', function (Blueprint $t) {
                $t->char('id', 26)->primary();
                $t->char('organization_id', 26)->index();
                $t->string('name', 120);
                $t->unsignedBigInteger('price')->default(0);
                $t->boolean('active')->default(true);
                $t->unsignedInteger('version')->default(1);
                $t->timestamps();
                $t->unique(['organization_id', 'name']);
            });
        }

        if (! Schema::hasTable('customer_preorders')) {
            Schema::create('customer_preorders', function (Blueprint $t) {
                $t->char('id', 26)->primary();
                $t->char('organization_id', 26)->index();
                $t->char('store_id', 26)->index();
                $t->string('number', 80);
                $t->string('customer_name', 120);
                $t->string('customer_phone', 40)->default('');
                $t->date('pickup_on');
                $t->string('status', 30)->default('open');
                $t->json('lines');
                $t->unsignedBigInteger('total_amount')->default(0);
                $t->unsignedBigInteger('deposit_amount')->default(0);
                $t->unsignedBigInteger('paid_amount')->default(0);
                $t->json('payments')->nullable();
                $t->text('note')->nullable();
                $t->unsignedInteger('version')->default(1);
                $t->unsignedBigInteger('created_by');
                $t->timestamps();
                $t->unique(['organization_id', 'number']);
            });
        }

        if (! Schema::hasTable('stock_releases')) {
            Schema::create('stock_releases', function (Blueprint $t) {
                $t->char('id', 26)->primary();
                $t->char('organization_id', 26)->index();
                $t->char('store_id', 26)->index();
                $t->char('inventory_batch_id', 26)->index();
                $t->string('purpose', 30); // sample_promo | staff_meal | owner_draw
                $t->string('bucket', 20);  // usable | opened | ready
                $t->unsignedInteger('quantity_pieces');
                $t->unsignedBigInteger('cost_idr')->nullable();
                $t->text('note');
                $t->unsignedBigInteger('actor_id');
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('store_transfers')) {
            Schema::create('store_transfers', function (Blueprint $t) {
                $t->char('id', 26)->primary();
                $t->char('organization_id', 26)->index();
                $t->string('number', 80);
                $t->char('from_store_id', 26)->index();
                $t->char('to_store_id', 26)->index();
                $t->string('status', 20)->default('in_transit'); // in_transit | received | cancelled
                $t->json('lines');
                $t->text('note')->nullable();
                $t->unsignedInteger('version')->default(1);
                $t->unsignedBigInteger('sent_by');
                $t->unsignedBigInteger('received_by')->nullable();
                $t->timestamp('sent_at')->nullable();
                $t->timestamp('received_at')->nullable();
                $t->timestamps();
                $t->unique(['organization_id', 'number']);
            });
        }

        if (! Schema::hasTable('retail_volume_tiers')) {
            Schema::create('retail_volume_tiers', function (Blueprint $t) {
                $t->char('id', 26)->primary();
                $t->char('organization_id', 26)->index();
                $t->char('product_id', 26)->index();
                $t->unsignedInteger('min_packs');
                $t->unsignedBigInteger('unit_price');
                $t->boolean('active')->default(true);
                $t->unsignedInteger('version')->default(1);
                $t->timestamps();
                $t->unique(['organization_id', 'product_id', 'min_packs']);
            });
        }

        if (! Schema::hasTable('booth_utilities')) {
            Schema::create('booth_utilities', function (Blueprint $t) {
                $t->char('id', 26)->primary();
                $t->char('organization_id', 26)->index();
                $t->char('store_id', 26)->index();
                $t->char('shift_id', 26)->nullable()->index();
                $t->string('utility_type', 30); // lpg | cooking_oil | other
                $t->string('quantity_label', 80);
                $t->unsignedBigInteger('cost_amount');
                $t->string('cash_account', 20)->default('kas_kecil');
                $t->date('recorded_on');
                $t->text('note')->nullable();
                $t->unsignedBigInteger('actor_id');
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['product_modifiers', 'customer_preorders', 'stock_releases', 'store_transfers', 'retail_volume_tiers', 'booth_utilities'] as $tbl) {
            if (Schema::hasTable($tbl) && DB::table($tbl)->exists()) {
                throw new \RuntimeException("Rollback ditolak: tabel {$tbl} sudah memiliki riwayat transaksi.");
            }
        }
        Schema::dropIfExists('booth_utilities');
        Schema::dropIfExists('retail_volume_tiers');
        Schema::dropIfExists('store_transfers');
        Schema::dropIfExists('stock_releases');
        Schema::dropIfExists('customer_preorders');
        Schema::dropIfExists('product_modifiers');
    }
};
