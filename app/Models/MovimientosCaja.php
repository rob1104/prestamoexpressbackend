<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class MovimientosCaja extends Model
{
    use LogsActivity;

    public const CATEGORIA_GASTO_GENERAL = 'GASTO_GENERAL';
    public const CATEGORIA_ENTRADA_CAJA = 'ENTRADA_CAJA';
    public const CATEGORIA_SALIDA_CAJA = 'SALIDA_CAJA';
    public const CATEGORIA_APERTURA = 'APERTURA';
    public const CATEGORIA_PRESTAMO = 'PRESTAMO';

    public const ESTATUS_ACTIVO = 'A';
    public const ESTATUS_CANCELADO = 'C';

    protected $fillable = [
        "caja_id",
        "boleta_id",
        "user_id",
        "tipo",
        "categoria_flujo",
        "monto",
        "denominacion",
        "referencia_id",
        "observaciones",
        "flujo_concepto_id",
        "recibido_por",
        "entregado_por",
        "autorizado_por",
        "adicional_1",
        "adicional_2",
        "es_pago_relacionado",
        "pagado",
        "folio_relacionado_id",
        "gasto_por_comprobar",
        "folio_gxc",
        "estatus",
        "user_cancelacion_id",
        "motivo_cancelacion",
        "fecha_cancelacion",
        "hora_cancelacion",
    ];

    protected $casts = [
        'denominacion' => 'array',
        'monto' => 'decimal:2',
        'es_pago_relacionado' => 'boolean',
        'pagado' => 'boolean',
        'gasto_por_comprobar' => 'boolean',
    ];

    public function boleta()
    {
        return $this->belongsTo(Boleta::class);
    }

    public function caja()
    {
        return $this->belongsTo(Caja::class);
    }

    public function conceptoFlujo()
    {
        return $this->belongsTo(FlujoConcepto::class, 'flujo_concepto_id');
    }

    public function folioRelacionado()
    {
        return $this->belongsTo(self::class, 'folio_relacionado_id');
    }

    public function movimientosPagados()
    {
        return $this->hasMany(self::class, 'folio_relacionado_id');
    }

    public function usuarioCancelacion()
    {
        return $this->belongsTo(User::class, 'user_cancelacion_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->useLogName('Caja Movimientos');
    }
}
