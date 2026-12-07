<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('isu_strategis_trackings', function (Blueprint $table): void {
            $table->unsignedInteger('siklus_ke')->default(1);
            $table->unsignedInteger('durasi_aktual_terakumulasi')->default(0);
            $table->dateTime('aktif_mulai_pada')->nullable();
            $table->dateTime('pending_pada')->nullable();
            $table->dropUnique(['isu_strategis_no', 'tahap_ke']);
            $table->unique(
                ['isu_strategis_no', 'tahap_ke', 'siklus_ke'],
                'tracking_issue_stage_cycle_unique',
            );
        });

        DB::table('isu_strategis_trackings')
            ->where('status', 'ACTIVE')
            ->update(['aktif_mulai_pada' => DB::raw('mulai_pada')]);
    }

    public function down(): void
    {
        Schema::table('isu_strategis_trackings', function (Blueprint $table): void {
            $table->dropUnique('tracking_issue_stage_cycle_unique');
            $table->dropColumn([
                'siklus_ke',
                'durasi_aktual_terakumulasi',
                'aktif_mulai_pada',
                'pending_pada',
            ]);
            $table->unique(['isu_strategis_no', 'tahap_ke']);
        });
    }
};
