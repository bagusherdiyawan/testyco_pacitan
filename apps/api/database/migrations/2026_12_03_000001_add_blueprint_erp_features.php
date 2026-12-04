<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_approval_policies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->unique();
            $table->unsignedBigInteger('purchase_manager_limit')->nullable();
            $table->unsignedBigInteger('expense_manager_limit')->nullable();
            $table->unsignedBigInteger('adjustment_manager_limit')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->text('note')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::table('erp_operator_grants', function (Blueprint $table) {
            $table->string('scope', 40)->default('production')->after('store_id');
        });

        Schema::table('erp_materials', function (Blueprint $table) {
            $table->string('category', 32)->default('raw_material')->after('unit');
        });

        Schema::table('erp_purchases', function (Blueprint $table) {
            $table->ulid('supplier_id')->nullable()->change();
            $table->unsignedBigInteger('additional_cost')->default(0)->after('total_amount');
            $table->string('additional_cost_note', 255)->nullable()->after('additional_cost');
            $table->string('cash_account', 40)->nullable()->after('additional_cost_note');
        });

        Schema::table('erp_productions', function (Blueprint $table) {
            $table->json('outputs')->nullable()->after('output_material_lot_id');
        });

        Schema::create('retail_customers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->string('name', 160);
            $table->string('phone', 60)->default('');
            $table->text('address')->nullable();
            $table->string('default_scheme', 24)->default('consignment');
            $table->unsignedSmallInteger('credit_days')->default(7);
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::create('retail_frozen_transactions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->ulid('store_id')->index();
            $table->ulid('customer_id')->index();
            $table->string('number', 80);
            $table->string('scheme', 24);
            $table->string('status', 24)->default('open');
            $table->date('sent_on');
            $table->date('due_on')->nullable();
            $table->unsignedBigInteger('total_sent_value')->default(0);
            $table->unsignedBigInteger('total_sold_value')->default(0);
            $table->unsignedBigInteger('total_paid_amount')->default(0);
            $table->unsignedBigInteger('outstanding_amount')->default(0);
            $table->json('lines');
            $table->json('reconciliations');
            $table->json('payments');
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['organization_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retail_frozen_transactions');
        Schema::dropIfExists('retail_customers');
        Schema::dropIfExists('erp_approval_policies');

        Schema::table('erp_productions', function (Blueprint $table) {
            $table->dropColumn('outputs');
        });

        Schema::table('erp_purchases', function (Blueprint $table) {
            $table->dropColumn(['additional_cost', 'additional_cost_note', 'cash_account']);
        });

        Schema::table('erp_materials', function (Blueprint $table) {
            $table->dropColumn('category');
        });

        Schema::table('erp_operator_grants', function (Blueprint $table) {
            $table->dropColumn('scope');
        });
    }
};
