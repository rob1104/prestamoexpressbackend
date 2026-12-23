<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class CarteraAjuste extends Model
{
    use LogsActivity;

    public const CAMPOS_RESUMEN = [
        'gastos_cartera_pendiente',
        'gastos_pendientes_pago',
        'saldo_en_caja',
        'contratos_vigentes',
        'compras_menores_100',
        'entradas_prestamo',
        'recargos',
        'almacenaje',
        'venta_aparatos',
        'venta_oro',
        'entradas_varias',
        'abonitos',
        'ajuste_redondeo',
        'ajuste_diferencial',
    ];

    protected $fillable = [
        'activo',
        'bloqueado',
        'fecha_corte_migracion',
        'capital_objetivo_vb6',
        'gastos_cartera_pendiente',
        'gastos_pendientes_pago',
        'saldo_en_caja',
        'contratos_vigentes',
        'compras_menores_100',
        'entradas_prestamo',
        'recargos',
        'almacenaje',
        'venta_aparatos',
        'venta_oro',
        'entradas_varias',
        'abonitos',
        'ajuste_redondeo',
        'ajuste_diferencial',
        'saldo_inicial_cartera_capital',
        'saldo_inicial_cartera_comision',
        'motivo',
        'user_id',
    ];

    protected $casts = [
        'activo' => 'boolean',
        'bloqueado' => 'boolean',
        'capital_objetivo_vb6' => 'decimal:2',
        'gastos_cartera_pendiente' => 'decimal:2',
        'gastos_pendientes_pago' => 'decimal:2',
        'saldo_en_caja' => 'decimal:2',
        'contratos_vigentes' => 'decimal:2',
        'compras_menores_100' => 'decimal:2',
        'entradas_prestamo' => 'decimal:2',
        'recargos' => 'decimal:2',
        'almacenaje' => 'decimal:2',
        'venta_aparatos' => 'decimal:2',
        'venta_oro' => 'decimal:2',
        'entradas_varias' => 'decimal:2',
        'abonitos' => 'decimal:2',
        'ajuste_redondeo' => 'decimal:2',
        'ajuste_diferencial' => 'decimal:2',
        'saldo_inicial_cartera_capital' => 'decimal:2',
        'saldo_inicial_cartera_comision' => 'decimal:2',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function activoGlobal(): ?self
    {
        return self::where('activo', true)->orderByDesc('id')->first();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->useLogName('Cartera Ajustes');
    }
}
