<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class Pago extends Model
{
    use HasFactory;
    //
    protected $fillable = [
        'boleta_id',
        'no_pago',
        'fecha',
        'tipo_movimiento',
        'interestotal',
        'prestamo',
        'capital',
        'interescapitalizado',
        'ivaIC',
        'recargosNormal',
        'recargoscorridos',
        'dias_vencidos',
        'importe',
        'user_id',
        'user_cancelacion_id',
        'fecha_cancelacion',
        'motivo_cancelacion',
        'estatus',
        'tipoPrestamo',
        'totalPagado',
        'totalRecibido',
        'caja_id',
    ];

    protected $casts = [
        'prestamo' => 'decimal:2',
        'interestotal' => 'decimal:2',
        'capital' => 'decimal:2',
        'interescapitalizado' => 'decimal:2',
        'ivaIC' => 'decimal:2',
        'recargosNormal' => 'decimal:2',
        'recargoscorridos' => 'decimal:2',
        'importe' => 'decimal:2',
        'totalPagado' => 'decimal:2',
        'totalRecibido' => 'decimal:2',
    ];

    public function boleta()
    {
        return $this->belongsTo(Boleta::class, 'boleta_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
