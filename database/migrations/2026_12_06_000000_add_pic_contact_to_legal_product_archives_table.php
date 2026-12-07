<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legal_product_archives', function (Blueprint $table): void {
            $table->string('pic_unit')->nullable();
            $table->string('pic_whatsapp', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('legal_product_archives', function (Blueprint $table): void {
            $table->dropColumn(['pic_unit', 'pic_whatsapp']);
        });
    }
};
