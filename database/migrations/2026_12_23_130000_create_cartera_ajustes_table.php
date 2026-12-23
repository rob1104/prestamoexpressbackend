<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cartera_ajustes', function (Blueprint $table) {
            $table->id();
            $table->boolean('activo')->default(true)->index();
            $table->boolean('bloqueado')->default(false);
            $table->date('fecha_corte_migracion')->nullable();

            // Meta de referencia VB6 (solo comparativa)
            $table->decimal('capital_objetivo_vb6', 14, 2)->default(0);

            // Ajustes (+/-) sobre Resumen de Capital
            $table->decimal('gastos_cartera_pendiente', 14, 2)->default(0);
            $table->decimal('gastos_pendientes_pago', 14, 2)->default(0);
            $table->decimal('saldo_en_caja', 14, 2)->default(0);
            $table->decimal('contratos_vigentes', 14, 2)->default(0);
            $table->decimal('compras_menores_100', 14, 2)->default(0);
            $table->decimal('entradas_prestamo', 14, 2)->default(0);
            $table->decimal('recargos', 14, 2)->default(0);
            $table->decimal('almacenaje', 14, 2)->default(0);
            $table->decimal('venta_aparatos', 14, 2)->default(0);
            $table->decimal('venta_oro', 14, 2)->default(0);
            $table->decimal('entradas_varias', 14, 2)->default(0);
            $table->decimal('abonitos', 14, 2)->default(0);
            $table->decimal('ajuste_redondeo', 14, 2)->default(0);
            $table->decimal('ajuste_diferencial', 14, 2)->default(0);

            // Saldos iniciales opcionales de Cartera (Página 1 PDF Sicae0208020103.RPT)
            $table->decimal('saldo_inicial_cartera_capital', 14, 2)->default(0);
            $table->decimal('saldo_inicial_cartera_comision', 14, 2)->default(0);

            // Auditoría
            $table->string('motivo', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cartera_ajustes');
    }
};
