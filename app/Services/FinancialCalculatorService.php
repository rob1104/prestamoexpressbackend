<?php

namespace App\Services;

use App\Models\ComisionConfig;
use App\Models\Promocion;
use App\Models\SucursalConfig;
use Carbon\Carbon;

/**
 * Motor financiero server-side con precisión decimal (bcmath) alineado a SICAe2015.
 * Ref: docs/migracion_sicae2015/05_reglas_financieras.md
 */
class FinancialCalculatorService
{
    public function __construct(
        private readonly FechaVencimientoService $fechaService = new FechaVencimientoService(),
        private readonly RecargoService $recargoService = new RecargoService(),
    ) {}

    public function calcularValorComercial(float|string $prestamo, ?SucursalConfig $config = null): float
    {
        $config ??= SucursalConfig::first();
        $pAvaluo = (string) ($config->p_avaluo ?? '10.00');
        $factor = bcadd('1', bcdiv($pAvaluo, '100', 8), 8);

        return $this->round2(bcmul($this->dec($prestamo), $factor, 6));
    }

    /**
     * Determina la tasa de comisión para Empeño Tradicional según plazo y promoción.
     * Ref: tradicional.txt DeterminaComision (L.2171)
     */
    public function calcularTasaTradicional(
        int $plazoDias,
        ?Promocion $promocion = null,
        ?SucursalConfig $config = null
    ): float {
        $config ??= SucursalConfig::first();
        $base = (string) ($config->p_comision ?? '20.00');

        if ($promocion && (float) $promocion->cambio_comision > 0) {
            return $this->round2((string) $promocion->cambio_comision);
        }

        if ($plazoDias <= 1) {
            return 0.33;
        }

        if ($plazoDias === 7) {
            return $this->round2(bcdiv($base, '4', 6));
        }

        if ($plazoDias === 15) {
            return $this->round2(bcdiv($base, '2', 6));
        }

        // Plazo 30 días (mensual)
        if ($promocion && (float) $promocion->descuento_interes > 0) {
            $desc = bcmul($base, bcdiv((string) $promocion->descuento_interes, '100', 8), 6);
            $tasa = bcsub($base, $desc, 6);
            return (float) round((float) $tasa, 0);
        }

        return $this->round2($base);
    }

    /**
     * Desglose de 5 componentes de comisión con ajuste de centavos en Almacenaje.
     * Ref: pagos.vb CalcularComisionesEnBaseAInteresReal (L.2346)
     *
     * @return array{almacenaje:float, administracion:float, custodia:float, interesdividido:float, iva_interes:float}
     */
    public function desglosarComision(float|string $comisionTotal, ?SucursalConfig $config = null): array
    {
        $config ??= SucursalConfig::first();
        $total = $this->dec($comisionTotal);

        if (bccomp($total, '0.00', 2) <= 0) {
            return [
                'almacenaje' => 0.00,
                'administracion' => 0.00,
                'custodia' => 0.00,
                'interesdividido' => 0.00,
                'iva_interes' => 0.00,
            ];
        }

        $pAlm = (string) ($config->p_almacenaje ?? '6.00');
        $pAdm = (string) ($config->p_administracion ?? '3.57');
        $pCus = (string) ($config->p_custodia ?? '4.00');
        $pInt = (string) ($config->p_interes_dividido ?? '4.50');
        $pIva = (string) ($config->p_iva_interes ?? '1.93');

        $sumaPesos = bcadd(bcadd(bcadd(bcadd($pAlm, $pAdm, 6), $pCus, 6), $pInt, 6), $pIva, 6);
        if (bccomp($sumaPesos, '0', 6) <= 0) {
            $pAlm = '6.00';
            $pAdm = '3.57';
            $pCus = '4.00';
            $pInt = '4.50';
            $pIva = '1.93';
            $sumaPesos = '20.00';
        }

        $mAlm = $this->round2Str(bcmul($total, bcdiv($pAlm, $sumaPesos, 10), 6));
        $mAdm = $this->round2Str(bcmul($total, bcdiv($pAdm, $sumaPesos, 10), 6));
        $mCus = $this->round2Str(bcmul($total, bcdiv($pCus, $sumaPesos, 10), 6));
        $mInt = $this->round2Str(bcmul($total, bcdiv($pInt, $sumaPesos, 10), 6));
        $mIva = $this->round2Str(bcmul($total, bcdiv($pIva, $sumaPesos, 10), 6));

        $sumaPartes = bcadd(bcadd(bcadd(bcadd($mAlm, $mAdm, 2), $mCus, 2), $mInt, 2), $mIva, 2);
        $diferencia = bcsub($total, $sumaPartes, 2);
        $mAlm = bcadd($mAlm, $diferencia, 2);

        return [
            'almacenaje' => (float) $mAlm,
            'administracion' => (float) $mAdm,
            'custodia' => (float) $mCus,
            'interesdividido' => (float) $mInt,
            'iva_interes' => (float) $mIva,
        ];
    }

    /**
     * Cálculo integral de una boleta Tradicional.
     */
    public function calcularTradicional(
        float|string $prestamo,
        int $plazoDias,
        Carbon|string $fechaBoleta,
        ?Promocion $promocion = null,
        ?SucursalConfig $config = null,
        ?float $tasaManual = null
    ): array {
        $config ??= SucursalConfig::first();
        $p = $this->dec($prestamo);
        $tasa = $tasaManual !== null
            ? $this->round2((string) $tasaManual)
            : $this->calcularTasaTradicional($plazoDias, $promocion, $config);

        $comision = $this->round2Str(bcmul($p, bcdiv((string) $tasa, '100', 8), 6));
        $pIva = (string) ($config->p_iva ?? '16.00');
        $ivaComision = $this->round2Str(bcmul($comision, bcdiv($pIva, '100', 8), 6));
        $totalPagar = bcadd($p, $comision, 2);
        $valorComercial = $this->calcularValorComercial($p, $config);
        $desglose = $this->desglosarComision($comision, $config);

        $diasRegalo = (int) ($promocion->dias_regalo ?? 0);
        $fechaVenc = $this->fechaService->calcularFechaVencimientoTradicional($fechaBoleta, $plazoDias, $diasRegalo);

        return [
            'prestamo' => (float) $p,
            'valor_comercial' => $valorComercial,
            'p_interes' => $tasa,
            'comision' => (float) $comision,
            'iva_comision' => (float) $ivaComision,
            'total_pagar' => (float) $totalPagar,
            'fecha_vencimiento' => $fechaVenc->format('Y-m-d'),
            'desglose' => $desglose,
        ];
    }

    /**
     * Bonificación Pago Fácil en Tradicional (50% días 0-15, 25% días 16-21).
     * Usa fechas calendario enteras para evitar el bug de Carbon 3.
     */
    public function calcularBonificacionPagoFacil(
        float|string $interes,
        int $diasPlazo,
        Carbon|string $fechaVencimiento,
        bool $aceptarPagoFacil = true,
        Carbon|string|null $fechaReferencia = null
    ): float {
        if (!$aceptarPagoFacil || $diasPlazo < 30) {
            return 0.00;
        }

        $hoy = $fechaReferencia ? Carbon::parse($fechaReferencia)->startOfDay() : now()->startOfDay();
        $venc = Carbon::parse($fechaVencimiento)->startOfDay();

        // Si ya venció, no aplica bonificación
        if ($hoy->gt($venc)) {
            return 0.00;
        }

        $diasRestantes = (int) $hoy->diffInDays($venc, false);
        $diasTranscurridos = max(0, $diasPlazo - $diasRestantes);

        $intStr = $this->dec($interes);
        if ($diasTranscurridos >= 0 && $diasTranscurridos <= 15) {
            return $this->round2(bcdiv($intStr, '2', 6));
        }

        if ($diasTranscurridos >= 16 && $diasTranscurridos <= 21) {
            return $this->round2(bcdiv($intStr, '4', 6));
        }

        return 0.00;
    }

    /**
     * Determina la tasa mensual para Plan Pagos desde comision_configs.
     * Ref: SisCasaEmpeñoFuncion.bas VerificaInteres (L.5356)
     */
    public function determinarTasaPagos(
        int $categoriaId,
        float|string $prestamo,
        int $meses,
        ?Promocion $promocion = null,
        ?SucursalConfig $config = null
    ): float {
        $config ??= SucursalConfig::first();
        $p = (float) $prestamo;

        $reglas = ComisionConfig::where('limite_inferior', '<=', $p)
            ->where('limite_superior', '>=', $p)
            ->where('mes_inferior', '<=', $meses)
            ->where('mes_superior', '>=', $meses)
            ->get();

        $tasaBase = null;
        foreach ($reglas as $r) {
            $cats = array_filter(explode('/', (string) $r->categorias), fn ($v) => $v !== '');
            if (in_array((string) $categoriaId, $cats, true)) {
                $tasaBase = (string) $r->porcentaje_comision;
                break;
            }
        }

        if ($tasaBase === null) {
            $tasaBase = (string) ($config->p_comision ?? '20.00');
        }

        if ($promocion && (float) $promocion->cambio_comision > 0) {
            return $this->round2((string) $promocion->cambio_comision);
        }

        if ($promocion && (float) $promocion->descuento_interes > 0) {
            $desc = bcmul($tasaBase, bcdiv((string) $promocion->descuento_interes, '100', 8), 6);
            return (float) round((float) bcsub($tasaBase, $desc, 6), 0);
        }

        return $this->round2($tasaBase);
    }

    /**
     * Genera tabla de amortización francesa (PMT) idéntica a SICAe2015.
     * Ref: PAGOS.txt CalculaPagos (L.1492), GeneraTablaAmortizacion (L.4545), DameUltimoPagosFijo (L.4678)
     */
    public function generarTablaAmortizacion(
        float|string $prestamo,
        int $meses,
        int $periodoId,
        float|string $tasaMensual,
        Carbon|string $fechaBoleta,
        int $diasRegalo = 0,
        ?SucursalConfig $config = null
    ): array {
        $config ??= SucursalConfig::first();
        $p = $this->dec($prestamo);

        $pagosPorMes = match ($periodoId) {
            1 => 4, // Semanal
            2 => 2, // Catorcenal
            3 => 2, // Quincenal
            4 => 1, // Mensual
            default => 1,
        };

        $totalCuotas = max(1, $meses * $pagosPorMes);
        $rateFloat = ((float) $tasaMensual / 100.0) / $pagosPorMes;
        $rateStr = bcdiv(bcdiv((string) $tasaMensual, '100', 10), (string) $pagosPorMes, 10);

        // Cuota fija PMT redondeada a pesos enteros (SICAe2015)
        if ($rateFloat > 0) {
            $pow = pow(1 + $rateFloat, $totalCuotas);
            $pmtExacto = (float) $p * ($rateFloat * $pow) / ($pow - 1);
        } else {
            $pmtExacto = (float) $p / $totalCuotas;
        }
        $pagoFijo = (float) round($pmtExacto, 0);
        $pagoFijoStr = $this->dec($pagoFijo);

        // Primera pasada para calcular último pago ajustado a pesos (DameUltimoPagosFijo)
        $saldoSim = $p;
        $ultimoPago = $pagoFijo;
        for ($i = 1; $i <= $totalCuotas; $i++) {
            $intSim = $this->round2Str(bcmul($saldoSim, $rateStr, 6));
            $capSim = bcsub($pagoFijoStr, $intSim, 2);
            $saldoSim = bcsub($saldoSim, $capSim, 2);
            if ($i === $totalCuotas) {
                $totalUltimo = bcadd(bcadd($intSim, $capSim, 2), $saldoSim, 2);
                $ultimoPago = (float) round((float) $totalUltimo, 0);
            }
        }
        $ultimoPagoStr = $this->dec($ultimoPago);

        // Segunda pasada: construir tabla oficial con saldo final exacto 0.00
        $pIva = (string) ($config->p_iva ?? '16.00');
        $factorIva = bcadd('1', bcdiv($pIva, '100', 8), 8);

        $saldoInicial = $p;
        $cuotas = [];
        $totalIntereses = '0.00';
        $totalPagar = '0.00';

        for ($i = 1; $i <= $totalCuotas; $i++) {
            $cuotaStr = ($i === $totalCuotas) ? $ultimoPagoStr : $pagoFijoStr;
            $interes = $this->round2Str(bcmul($saldoInicial, $rateStr, 6));
            $capital = bcsub($cuotaStr, $interes, 2);
            $saldoFinal = bcsub($saldoInicial, $capital, 2);

            // Ajuste de centavos en la última cuota para garantizar saldo final = 0.00
            if ($i === $totalCuotas && bccomp($saldoFinal, '0.00', 2) !== 0) {
                $capital = bcadd($capital, $saldoFinal, 2);
                $interes = bcsub($interes, $saldoFinal, 2);
                $saldoFinal = '0.00';
            }

            $interesSinIva = $this->round2Str(bcdiv($interes, $factorIva, 6));
            $ivaInteres = bcsub($interes, $interesSinIva, 2);
            $desglose = $this->desglosarComision($interes, $config);
            $fechaVenc = $this->fechaService->calcularFechaVencimientoPago($fechaBoleta, $periodoId, $i, $diasRegalo);

            $cuotas[] = [
                'num_pago' => $i,
                'no_pago' => str_pad((string) $i, 2, '0', STR_PAD_LEFT) . '/' . str_pad((string) $totalCuotas, 2, '0', STR_PAD_LEFT),
                'fecha_vencimiento_raw' => $fechaVenc->format('Y-m-d'),
                'saldo_inicial' => (float) $saldoInicial,
                'capital' => (float) $capital,
                'comision' => (float) $interes,
                'interes_sin_iva' => (float) $interesSinIva,
                'iva_interes' => (float) $ivaInteres,
                'pago_requerido' => (float) $cuotaStr,
                'saldo_final' => (float) $saldoFinal,
                'desglose' => $desglose,
            ];

            $totalIntereses = bcadd($totalIntereses, $interes, 2);
            $totalPagar = bcadd($totalPagar, $cuotaStr, 2);
            $saldoInicial = $saldoFinal;
        }

        $ivaComisionTotal = $this->round2Str(bcmul($totalIntereses, bcdiv($pIva, '100', 8), 6));
        $ultimaFecha = end($cuotas)['fecha_vencimiento_raw'];

        return [
            'prestamo' => (float) $p,
            'valor_comercial' => $this->calcularValorComercial($p, $config),
            'p_interes' => $this->round2((string) $tasaMensual),
            'numero_pagos' => $totalCuotas,
            'pago_fijo' => $pagoFijo,
            'ultimo_pago' => $ultimoPago,
            'comision' => (float) $totalIntereses,
            'iva_comision' => (float) $ivaComisionTotal,
            'total_pagar' => (float) $totalPagar,
            'fecha_vencimiento' => $ultimaFecha,
            'calendario' => $cuotas,
        ];
    }

    public function calcularRecargos(float|string $importeBase, int $diasVencidos): float
    {
        return $this->recargoService->calcular($importeBase, $diasVencidos);
    }

    private function dec(float|string $val): string
    {
        return number_format((float) $val, 2, '.', '');
    }

    private function round2(string $val): float
    {
        return round((float) $val, 2);
    }

    private function round2Str(string $val): string
    {
        return number_format(round((float) $val, 2), 2, '.', '');
    }
}
