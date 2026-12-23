<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boletas', function (Blueprint $table) {
            if (!Schema::hasColumn('boletas', 'prestamo_original')) {
                $table->decimal('prestamo_original', 12, 2)->nullable()->after('prestamo');
            }
            if (!Schema::hasColumn('boletas', 'aceptar_pago_facil')) {
                $table->boolean('aceptar_pago_facil')->default(true)->after('estatus');
            }
        });

        // Poblar prestamo_original con el prestamo actual en registros existentes
        DB::table('boletas')
            ->whereNull('prestamo_original')
            ->update(['prestamo_original' => DB::raw('prestamo')]);
    }

    public function down(): void
    {
        Schema::table('boletas', function (Blueprint $table) {
            if (Schema::hasColumn('boletas', 'prestamo_original')) {
                $table->dropColumn('prestamo_original');
            }
            if (Schema::hasColumn('boletas', 'aceptar_pago_facil')) {
                $table->dropColumn('aceptar_pago_facil');
            }
        });
    }
};
