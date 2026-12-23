<?php

namespace App\Services;

use App\Models\Abonito;

class AbonitoService
{
    public function saldoDisponible(int $boletaId): float
    {
        return round((float) Abonito::where('boleta_id', $boletaId)
            ->where('estatus', 'NO')
            ->sum('monto'), 2);
    }

    /**
     * Calcula cuánto saldo en custodia se aplicaría (sin modificar la BD) hasta el tope $totalPagar.
     */
    public function calcularAplicable(int $boletaId, float $totalPagar): float
    {
        if ($totalPagar <= 0) {
            return 0.0;
        }

        $abonitos = Abonito::where('boleta_id', $boletaId)
            ->where('estatus', 'NO')
            ->orderBy('id')
            ->get();

        $aplicado = 0.0;
        foreach ($abonitos as $a) {
            $monto = (float) $a->monto;
            if (round($aplicado + $monto, 2) <= round($totalPagar, 2)) {
                $aplicado = round($aplicado + $monto, 2);
            }
        }

        return $aplicado;
    }

    /**
     * Marca los abonitos aplicados como estatus='SI' y los liga al pago generado.
     * Devuelve el monto total descontado del efectivo a cobrar.
     */
    public function aplicarAlPago(int $boletaId, int $pagoId, float $totalPagar, bool $aplicar = true): float
    {
        if (!$aplicar || $totalPagar <= 0) {
            return 0.0;
        }

        $abonitos = Abonito::where('boleta_id', $boletaId)
            ->where('estatus', 'NO')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $aplicado = 0.0;
        $idsAplicados = [];

        foreach ($abonitos as $a) {
            $monto = (float) $a->monto;
            if (round($aplicado + $monto, 2) <= round($totalPagar, 2)) {
                $aplicado = round($aplicado + $monto, 2);
                $idsAplicados[] = $a->id;
            }
        }

        if (!empty($idsAplicados)) {
            Abonito::whereIn('id', $idsAplicados)->update([
                'estatus' => 'SI',
                'pago_id' => $pagoId,
            ]);
        }

        return $aplicado;
    }
}
