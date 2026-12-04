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
            $t->boolean('qc_required')->default(true);
        });
    }

    public function down(): void
    {
        if (DB::table('erp_materials')->where('qc_required', false)->exists()) {
            throw new RuntimeException('Konfigurasi QC bahan yang sudah digunakan tidak boleh dihapus.');
        }
        Schema::table('erp_materials', function (Blueprint $t) {
            $t->dropColumn('qc_required');
        });
    }
};
