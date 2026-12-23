<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class CotizacionPlata extends Model
{
    use LogsActivity;

    protected $table = 'cotizacion_platas';

    protected $fillable = [
        'ley',
        'descripcion',
        'precio_nuevo',
        'precio_bueno',
        'precio_excelente',
        'precio_compra',
    ];

    protected $casts = [
        'precio_nuevo' => 'decimal:2',
        'precio_bueno' => 'decimal:2',
        'precio_excelente' => 'decimal:2',
        'precio_compra' => 'decimal:2',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->useLogName('COTIZACIONES_PLATA');
    }
}
