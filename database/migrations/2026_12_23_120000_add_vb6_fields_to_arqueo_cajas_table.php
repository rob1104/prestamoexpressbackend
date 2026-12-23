<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('arqueo_cajas', function (Blueprint $table) {
            if (!Schema::hasColumn('arqueo_cajas', 'fecha_arqueo')) {
                $table->date('fecha_arqueo')->nullable()->after('user_id')->index();
            }
            if (!Schema::hasColumn('arqueo_cajas', 'contador')) {
                $table->integer('contador')->default(1)->after('fecha_arqueo');
            }
            if (!Schema::hasColumn('arqueo_cajas', 'fondo_fijo')) {
                $table->decimal('fondo_fijo', 12, 2)->default(0)->after('diferencia');
            }
            if (!Schema::hasColumn('arqueo_cajas', 'gastos_por_comprobar')) {
                $table->decimal('gastos_por_comprobar', 12, 2)->default(0)->after('fondo_fijo');
            }
            if (!Schema::hasColumn('arqueo_cajas', 'estado_cuadre')) {
                $table->string('estado_cuadre', 20)->nullable()->after('gastos_por_comprobar');
            }
            if (!Schema::hasColumn('arqueo_cajas', 'observaciones')) {
                $table->string('observaciones', 200)->nullable()->after('estado_cuadre');
            }
        });

        // Backfill registros existentes
        $rows = DB::table('arqueo_cajas')->whereNull('fecha_arqueo')->get();
        foreach ($rows as $row) {
            $fecha = $row->created_at ? substr((string) $row->created_at, 0, 10) : now()->toDateString();
            $diff = (float) $row->diferencia;
            $estado = abs($diff) < 0.01 ? 'CUADRADO' : ($diff > 0 ? 'SOBRANTE' : 'FALTANTE');

            DB::table('arqueo_cajas')->where('id', $row->id)->update([
                'fecha_arqueo' => $fecha,
                'contador' => 1,
                'estado_cuadre' => $estado,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('arqueo_cajas', function (Blueprint $table) {
            $columns = [
                'fecha_arqueo',
                'contador',
                'fondo_fijo',
                'gastos_por_comprobar',
                'estado_cuadre',
                'observaciones',
            ];
            $existing = array_filter($columns, fn ($col) => Schema::hasColumn('arqueo_cajas', $col));
            if (!empty($existing)) {
                $table->dropColumn(array_values($existing));
            }
        });
    }
};
