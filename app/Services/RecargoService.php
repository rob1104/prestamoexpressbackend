<?php

namespace App\Services;

use App\Models\RecargoConfig;

/**
 * Replica exactamente DameTotalRecargos(Importe, DV) de SisCasaEmpeñoFuncion.bas (L.5941).
 *
 * - Base en Tradicional: Capital + Interes
 * - Base en Pagos Fijos: PagoFijo (monto de la cuota vencida)
 * - Tipo 'T': Importe * (valor / 100)
 * - Tipo 'D': Importe * (valor / 100) * diasVencidos
 * - Redondeo a pesos enteros y piso mínimo obligatorio de $5.00 si diasVencidos >= 1.
 */
class RecargoService
{
    public const PISO_MINIMO_RECARGO = '5.00';

    public function calcular(float|string $importeBase, int $diasVencidos): float
    {
        if ($diasVencidos <= 0) {
            return 0.00;
        }

        $base = number_format((float) $importeBase, 2, '.', '');
        if (bccomp($base, '0.00', 2) <= 0) {
            return 0.00;
        }

        $regla = RecargoConfig::where('dia_inicio', '<=', $diasVencidos)
            ->where('dia_fin', '>=', $diasVencidos)
            ->orderBy('dia_inicio', 'asc')
            ->first();

        if (!$regla) {
            // Fallback al tramo más alto si supera dia_fin configurado
            $regla = RecargoConfig::orderByDesc('dia_fin')->first();
        }

        if (!$regla) {
            return (float) self::PISO_MINIMO_RECARGO;
        }

        $tasa = bcdiv((string) $regla->valor, '100', 8);
        $tipo = strtoupper(trim((string) $regla->tipo));

        if ($tipo === 'T') {
            $bruto = bcmul($base, $tasa, 6);
        } else {
            // Tipo 'D' (diario por días vencidos)
            $diario = bcmul($base, $tasa, 6);
            $bruto = bcmul($diario, (string) $diasVencidos, 6);
        }

        // SICAe2015: Val(Format(x, "000000000000000")) -> redondeo a entero
        $recargoEntero = number_format(round((float) $bruto, 0), 2, '.', '');

        if (bccomp($recargoEntero, self::PISO_MINIMO_RECARGO, 2) < 0) {
            return (float) self::PISO_MINIMO_RECARGO;
        }

        return (float) $recargoEntero;
    }
}
