<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ArqueoCaja extends Model
{
    use HasFactory;

    protected $fillable = [
        'caja_id',
        'user_id',
        'fecha_arqueo',
        'contador',
        'importe_sistema',
        'importe_arqueo',
        'diferencia',
        'fondo_fijo',
        'gastos_por_comprobar',
        'estado_cuadre',
        'observaciones',
        'desglose'
    ];

    protected $casts = [
        'desglose' => 'array',
        'importe_sistema' => 'decimal:2',
        'importe_arqueo' => 'decimal:2',
        'diferencia' => 'decimal:2',
        'fondo_fijo' => 'decimal:2',
        'gastos_por_comprobar' => 'decimal:2',
        'contador' => 'integer',
    ];

    public function caja()
    {
        return $this->belongsTo(Caja::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
