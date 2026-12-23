<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movimientos_cajas', function (Blueprint $table) {
            if (!Schema::hasColumn('movimientos_cajas', 'categoria_flujo')) {
                $table->string('categoria_flujo', 30)->nullable()->after('tipo')->index();
            }
            if (!Schema::hasColumn('movimientos_cajas', 'pagado')) {
                $table->boolean('pagado')->default(false)->after('es_pago_relacionado')->index();
            }
            if (!Schema::hasColumn('movimientos_cajas', 'folio_relacionado_id')) {
                $table->unsignedBigInteger('folio_relacionado_id')->nullable()->after('pagado')->index();
            }
            if (!Schema::hasColumn('movimientos_cajas', 'gasto_por_comprobar')) {
                $table->boolean('gasto_por_comprobar')->default(false)->after('folio_relacionado_id');
            }
            if (!Schema::hasColumn('movimientos_cajas', 'folio_gxc')) {
                $table->unsignedBigInteger('folio_gxc')->nullable()->after('gasto_por_comprobar')->index();
            }
            if (!Schema::hasColumn('movimientos_cajas', 'estatus')) {
                $table->char('estatus', 1)->default('A')->after('folio_gxc')->index();
            }
            if (!Schema::hasColumn('movimientos_cajas', 'user_cancelacion_id')) {
                $table->unsignedBigInteger('user_cancelacion_id')->nullable()->after('estatus');
            }
            if (!Schema::hasColumn('movimientos_cajas', 'motivo_cancelacion')) {
                $table->string('motivo_cancelacion', 120)->nullable()->after('user_cancelacion_id');
            }
            if (!Schema::hasColumn('movimientos_cajas', 'fecha_cancelacion')) {
                $table->date('fecha_cancelacion')->nullable()->after('motivo_cancelacion');
            }
            if (!Schema::hasColumn('movimientos_cajas', 'hora_cancelacion')) {
                $table->string('hora_cancelacion', 8)->nullable()->after('fecha_cancelacion');
            }
        });

        // Backfill de movimientos existentes para paridad con SICAE2015
        DB::table('movimientos_cajas')
            ->whereNull('categoria_flujo')
            ->whereNotNull('boleta_id')
            ->update(['categoria_flujo' => 'PRESTAMO']);

        DB::table('movimientos_cajas')
            ->whereNull('categoria_flujo')
            ->where('observaciones', 'like', 'Fondo de caja inicial%')
            ->update(['categoria_flujo' => 'APERTURA']);

        DB::table('movimientos_cajas')
            ->whereNull('categoria_flujo')
            ->where('tipo', 'SALIDA')
            ->whereNotNull('flujo_concepto_id')
            ->whereNull('boleta_id')
            ->update(['categoria_flujo' => 'GASTO_GENERAL']);

        DB::table('movimientos_cajas')
            ->whereNull('categoria_flujo')
            ->where('tipo', 'SALIDA')
            ->whereNull('flujo_concepto_id')
            ->whereNull('boleta_id')
            ->update(['categoria_flujo' => 'SALIDA_CAJA']);

        DB::table('movimientos_cajas')
            ->whereNull('categoria_flujo')
            ->where('tipo', 'ENTRADA')
            ->whereNull('boleta_id')
            ->update(['categoria_flujo' => 'ENTRADA_CAJA']);

        DB::table('movimientos_cajas')
            ->whereNull('estatus')
            ->update(['estatus' => 'A']);
    }

    public function down(): void
    {
        Schema::table('movimientos_cajas', function (Blueprint $table) {
            $columns = [
                'categoria_flujo',
                'pagado',
                'folio_relacionado_id',
                'gasto_por_comprobar',
                'folio_gxc',
                'estatus',
                'user_cancelacion_id',
                'motivo_cancelacion',
                'fecha_cancelacion',
                'hora_cancelacion',
            ];
            $existing = array_filter($columns, fn ($col) => Schema::hasColumn('movimientos_cajas', $col));
            if (!empty($existing)) {
                $table->dropColumn(array_values($existing));
            }
        });
    }
};
