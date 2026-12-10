<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_stock_openings', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->foreignUlid('store_id')->constrained()->restrictOnDelete();
            $t->foreignUlid('product_id')->constrained()->restrictOnDelete();
            $t->string('sku', 60);
            $t->string('name', 120);
            $t->string('condition', 20);
            $t->unsignedInteger('pack_size');
            $t->string('batch_code', 80);
            $t->date('expires_on');
            $t->unsignedInteger('quantity_packs');
            $t->text('note');
            $t->string('status', 20)->index();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('decision_note')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->ulid('inventory_batch_id')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('partner_stock_openings')->exists()) {
            throw new RuntimeException('Pengajuan stok awal mitra sudah berisi data; tabel tidak dihapus.');
        }
        Schema::drop('partner_stock_openings');
    }
};
