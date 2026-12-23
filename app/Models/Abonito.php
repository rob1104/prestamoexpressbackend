<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Abonito extends Model
{
    use LogsActivity;

    protected $table = 'abonitos';

    protected $fillable = [
        'boleta_id',
        'caja_id',
        'user_id',
        'monto',
        'estatus',
        'pago_id',
        'motivo_cancelacion',
        'user_cancelacion_id',
        'fecha_cancelacion',
    ];

    protected $casts = [
        'monto' => 'decimal:2',
        'fecha_cancelacion' => 'datetime',
    ];

    public function boleta()
    {
        return $this->belongsTo(Boleta::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->useLogName('Abonitos');
    }
}
