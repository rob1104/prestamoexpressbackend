<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class BoletaPlazo extends Model
{
    use LogsActivity;

    protected $table = 'boleta_plazos';

    protected $fillable = [
        'boleta_id',
        'fecha_plazo',
        'motivo',
        'estatus',
        'user_id',
        'user_cancelacion_id',
        'motivo_cancelacion',
        'fecha_cancelacion',
    ];

    protected $casts = [
        'fecha_plazo' => 'date',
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
            ->useLogName('Boletas_Plazos');
    }
}
