<?php

namespace App\Services;

use App\Models\DiaFestivo;
use App\Models\SucursalConfig;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Replica las reglas de fechas de vencimiento de SICAe2015
 * (DameFechaVencimiento, DameFechaVencimientoTradicional, DameDiasVencidos).
 */
class FechaVencimientoService
{
    /** @var array<string, bool>|null */
    private ?array $festivosCache = null;

    public function calcularFechaVencimientoTradicional(
        Carbon|string $fechaBase,
        int $plazoDias,
        int $diasRegalo = 0,
        ?bool $tomarFestivos = null
    ): Carbon {
        $fecha = Carbon::parse($fechaBase)->startOfDay();

        // En SICAe2015 plazo = 1 (compra directa) vence el mismo día
        if ($plazoDias <= 1) {
            return $fecha;
        }

        $fecha->addDays($diasRegalo + $plazoDias);

        return $this->ajustarDiaHabil($fecha, $tomarFestivos);
    }

    public function calcularFechaVencimientoPago(
        Carbon|string $fechaBase,
        int $periodoId,
        int $numPago,
        int $diasRegalo = 0,
        ?bool $tomarFestivos = null
    ): Carbon {
        $fecha = Carbon::parse($fechaBase)->startOfDay()->addDays($diasRegalo);

        match ($periodoId) {
            1 => $fecha->addDays(7 * $numPago),   // Semanal
            2 => $fecha->addDays(14 * $numPago),  // Catorcenal
            3 => $fecha->addDays(15 * $numPago),  // Quincenal
            4 => $fecha->addDays(30 * $numPago),  // Mensual (30 días SICAe2015)
            default => $fecha->addDays(30 * $numPago),
        };

        return $this->ajustarDiaHabil($fecha, $tomarFestivos);
    }

    /**
     * Bucle VuelvoVerificar de SICAe2015:
     * Recorre domingos y días festivos activos hasta caer en día hábil.
     */
    public function ajustarDiaHabil(Carbon $fecha, ?bool $tomarFestivos = null): Carbon
    {
        $fecha = $fecha->copy()->startOfDay();
        $respetarFestivos = $tomarFestivos ?? $this->debeTomarFestivos();

        $iteraciones = 0;
        while ($iteraciones < 30) {
            $iteraciones++;
            $cambio = false;

            if ($fecha->dayOfWeek === Carbon::SUNDAY) {
                $fecha->addDay();
                $cambio = true;
            }

            if ($respetarFestivos && $this->esDiaFestivo($fecha)) {
                $fecha->addDay();
                $cambio = true;
            }

            if (!$cambio) {
                break;
            }
        }

        return $fecha;
    }

    /**
     * Calcula días vencidos usando fechas calendario enteras (evita bug float de Carbon 3).
     */
    public function calcularDiasVencidos(
        Carbon|string $fechaVencimiento,
        Carbon|string|null $fechaReferencia = null
    ): int {
        $venc = Carbon::parse($fechaVencimiento)->startOfDay();
        $hoy = $fechaReferencia ? Carbon::parse($fechaReferencia)->startOfDay() : now()->startOfDay();

        if ($hoy->lte($venc)) {
            return 0;
        }

        return (int) $venc->diffInDays($hoy);
    }

    public function esDiaFestivo(Carbon $fecha): bool
    {
        $mapa = $this->cargarFestivos();
        $clave = $fecha->day . '-' . $fecha->month;

        return isset($mapa[$clave]);
    }

    private function debeTomarFestivos(): bool
    {
        $config = SucursalConfig::first();
        return strtoupper((string) ($config->tomar_festivos ?? 'SI')) === 'SI';
    }

    /**
     * @return array<string, bool>
     */
    private function cargarFestivos(): array
    {
        if ($this->festivosCache !== null) {
            return $this->festivosCache;
        }

        $this->festivosCache = [];
        if (!Schema::hasTable('dias_festivos')) {
            return $this->festivosCache;
        }

        $festivos = DiaFestivo::where('activo', true)->get(['dia', 'mes']);
        foreach ($festivos as $f) {
            $this->festivosCache[$f->dia . '-' . $f->mes] = true;
        }

        return $this->festivosCache;
    }
}
