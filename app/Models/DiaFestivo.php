<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class DiaFestivo extends Model
{
    use LogsActivity;

    protected $table = 'dias_festivos';

    protected $fillable = [
        'dia',
        'mes',
        'descripcion',
        'activo',
    ];

    protected $casts = [
        'dia' => 'integer',
        'mes' => 'integer',
        'activo' => 'boolean',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->useLogName('DIAS_FESTIVOS');
    }
}
