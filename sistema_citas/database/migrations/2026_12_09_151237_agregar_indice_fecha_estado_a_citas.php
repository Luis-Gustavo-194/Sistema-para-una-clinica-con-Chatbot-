<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// HU14 y HU15: el panel del día y los reportes filtran las citas por fecha (o rango de fechas) y las agrupan por estado
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('citas', function (Blueprint $table) {
            if (! Schema::hasIndex('citas', 'citas_fecha_estado_index')) {
                $table->index(['fecha', 'estado'], 'citas_fecha_estado_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('citas', function (Blueprint $table) {
            $table->dropIndex('citas_fecha_estado_index');
        });
    }
};
