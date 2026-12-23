<?php

namespace App\Services;

use App\Enums\TipoMovimientoPago;
use App\Models\Boleta;
use App\Models\CierreDiario;
use App\Models\SucursalConfig;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CierreService
{
    public static function checkStatus(): array
    {
        $ahora = Carbon::now();
        $hoy = $ahora->copy()->startOfDay();
        $ayer = $ahora->copy()->subDay()->startOfDay();

        $configDB = SucursalConfig::first();
        if (!$configDB) {
            throw new \Exception("No se encontró la configuración de la sucursal.");
        }

        $horaCierre = $configDB->hora_cierre  ?? '18:00:00';

        $ultimoCierre = DB::table('cierre_diarios')->latest('fecha_cierre')->first();


        $fechaUltimo = $ultimoCierre ? Carbon::parse($ultimoCierre->fecha_cierre)->startOfDay() : null;
        
        $diasFaltantes = ($fechaUltimo && $fechaUltimo->lt($ayer))
            ? (int) $fechaUltimo->diffInDays($ayer)
            : 0;
        $pendiente = $diasFaltantes > 0;
        $hoyCerrado = $fechaUltimo ? $fechaUltimo->gte($hoy) : false;

        $yaEsHora = $ahora->format('H:i:s') >= $horaCierre;
        $sugerirHoy = (!$pendiente && !$hoyCerrado && $yaEsHora);

        return [
            'pendiente' => $pendiente,
            'hoy_cerrado' => $hoyCerrado,
            'fecha_hoy' => $hoy->format('Y-m-d'),
            'dias_faltantes' => $diasFaltantes,
            'ultima_fecha' => $fechaUltimo ? $fechaUltimo->format('Y-m-d') : null,
            'ayer' => $ayer->format('Y-m-d'),
            'sugerir_cierre_hoy' => $sugerirHoy,
            'hora_configurada' => $horaCierre,
            'proxima_fecha_a_cerrar' => $fechaUltimo ? $fechaUltimo->copy()->addDay()->format('Y-m-d') : $hoy->format('Y-m-d'),
        ];
    }

    public static function ejecutarCierreManualmente(?string $fechaObjetivo = null)
    {
        return DB::transaction(function () use ($fechaObjetivo) {
            $hoy = now()->startOfDay();
            $diasProcesados = [];

            if ($fechaObjetivo) {
                $target = Carbon::parse($fechaObjetivo)->startOfDay();
                if ($target->gt($hoy)) {
                    throw new \Exception('La fecha del cierre diario no puede ser mayor a la fecha del sistema.');
                }
                if (CierreDiario::whereDate('fecha_cierre', $target->format('Y-m-d'))->exists()) {
                    throw new \Exception("La fecha {$target->format('Y-m-d')} ya está CERRADA.");
                }
            }

            $ultimoCierre = CierreDiario::latest('fecha_cierre')->first();

            if ($ultimoCierre) {
                $fechaAProcesar = Carbon::parse($ultimoCierre->fecha_cierre)->addDay()->startOfDay();
            } else {
                $minFecha = Boleta::min('created_at');
                $fechaAProcesar = $minFecha ? Carbon::parse($minFecha)->startOfDay() : $hoy->copy();
            }

            if ($fechaAProcesar->gt($hoy)) {
                return [
                    'status' => 'info',
                    'message' => 'El día de hoy ya se encuentra cerrado.',
                    'dias_cerrados' => [],
                    'fecha_corte' => $hoy->format('Y-m-d'),
                ];
            }

            // Regla exacta SICAe2015 (SisCasaEmpeño0208010807.frm):
            // - Si hay días atrasados (< hoy), cierra todos los días pendientes hasta ayer, dejando HOY abierto.
            // - Si ya está al día hasta ayer (fechaAProcesar == hoy), cierra HOY.
            if ($fechaAProcesar->lt($hoy)) {
                $limite = $fechaObjetivo ? Carbon::parse($fechaObjetivo)->startOfDay() : $hoy->copy()->subDay();
                if ($limite->gte($hoy)) {
                    $limite = $hoy->copy()->subDay();
                }

                while ($fechaAProcesar->lte($limite)) {
                    if (!CierreDiario::whereDate('fecha_cierre', $fechaAProcesar->format('Y-m-d'))->exists()) {
                        self::procesarCierreDia($fechaAProcesar);
                        $diasProcesados[] = $fechaAProcesar->format('Y-m-d');
                    }
                    $fechaAProcesar->addDay();
                }
            } else {
                // Cierre del día de HOY (VDiasCierre == 0 en VB6)
                self::procesarCierreDia($hoy);
                $diasProcesados[] = $hoy->format('Y-m-d');
            }

            $fechaCorte = count($diasProcesados) > 0
                ? end($diasProcesados)
                : ($ultimoCierre ? Carbon::parse($ultimoCierre->fecha_cierre)->format('Y-m-d') : $hoy->format('Y-m-d'));

            return [
                'status' => 'success',
                'message' => count($diasProcesados) > 0
                    ? 'Corte diario procesado correctamente (' . count($diasProcesados) . ' día(s)).'
                    : 'El sistema ya está al día.',
                'dias_cerrados' => $diasProcesados,
                'fecha_corte' => $fechaCorte,
            ];
        });
    }

    /**
     * Regreso de Cierre Diario (SICAe2015: SisCasaEmpeño030601.frm).
     * Permite únicamente al Administrador revertir el último cierre (ej. si se cerró hoy por error).
     */
    public static function regresarUltimoCierre(string $motivo): array
    {
        return DB::transaction(function () use ($motivo) {
            $ultimo = CierreDiario::latest('fecha_cierre')->lockForUpdate()->first();
            if (!$ultimo) {
                throw new \Exception('No existen cierres diarios registrados para regresar.');
            }

            $fecha = Carbon::parse($ultimo->fecha_cierre)->format('Y-m-d');

            activity('CIERRE DIARIO')
                ->performedOn($ultimo)
                ->causedBy(auth()->user())
                ->withProperties(['fecha_regresada' => $fecha, 'motivo' => mb_strtoupper(trim($motivo))])
                ->log("Regreso de cierre diario de fecha {$fecha}");

            $ultimo->delete();

            return [
                'status' => 'success',
                'message' => "Se regresó el cierre diario de la fecha {$fecha}. El día quedó abierto nuevamente.",
                'fecha_regresada' => $fecha,
            ];
        });
    }

    private static function procesarCierreDia(Carbon $fecha): void
    {
        // 3. Préstamos nuevos desde boletas (usando prestamo_original para no distorsionar con abonos)
        $boletasStats = DB::table('boletas')
            ->whereDate('fecha_boleta', $fecha)
            ->whereNotIn('estatus', ['CA', 'ANULADO'])
            ->selectRaw("
                COUNT(*) as cant_boletas,
                SUM(COALESCE(prestamo_original, prestamo)) as prestamos_nuevos
            ")
            ->first();

        // 3b. Estadísticas detalladas de cobranza desde pagos usando TipoMovimientoPago
        $refrendo = TipoMovimientoPago::REFRENDO->value;
        $liquidacion = TipoMovimientoPago::LIQUIDACION->value;
        $abono = TipoMovimientoPago::ABONO_CAPITAL->value;
        $cuota = TipoMovimientoPago::PAGO_CUOTA->value;

        $stats = DB::table('pagos')
            ->whereDate('fecha', $fecha)
            ->where('estatus', 'A')
            ->selectRaw("
                SUM(CASE WHEN tipo_movimiento IN ({$liquidacion}, {$abono}, {$cuota}) THEN capital ELSE 0 END) as capital_recuperado,
                SUM(CASE WHEN tipo_movimiento IN ({$refrendo}, {$liquidacion}, {$abono}, {$cuota}) THEN interestotal ELSE 0 END) as interes_recuperado,
                SUM(recargosNormal) as recargos_cobrados,
                COUNT(CASE WHEN tipo_movimiento = {$refrendo} THEN 1 END) as cant_refrendos,
                COUNT(CASE WHEN tipo_movimiento = {$liquidacion} THEN 1 END) as cant_liquidaciones
            ")->first();

        // 4. Calcular Bonificaciones NC del día (vienen de la tabla nota_creditos)
        $bonificaciones = DB::table('nota_creditos')
            ->whereDate('created_at', $fecha)
            ->where('estatus', 'aplicado')
            ->sum('cantidad');

        // 5. Ventas de Joyería y Electrónicos
        $ventasJoyeria = DB::table('ventas_joyeria_pagos')
            ->whereDate('fecha_pago', $fecha)
            ->where('estatus', 'A')
            ->sum('importe');

        $ventasElectronicos = DB::table('ventas_electronicos_pagos')
            ->whereDate('fecha_pago', $fecha)
            ->where('estatus', 'A')
            ->sum('importe');

        // 6. Entradas y Salidas varias de Caja
        // Excluimos las que tengan referencia (para no duplicar ventas/préstamos si es que las registran ahí)
        $entradasOtros = DB::table('movimientos_cajas')
            ->whereDate('created_at', $fecha)
            ->where('tipo', 'ENTRADA')
            ->whereNull('referencia_id')
            ->sum('monto');

        $salidasOtros = DB::table('movimientos_cajas')
            ->whereDate('created_at', $fecha)
            ->where('tipo', 'SALIDA')
            ->whereNull('referencia_id')
            ->sum('monto');

        // 7. Guardar el registro maestro del día
        CierreDiario::create([
            'fecha_cierre' => $fecha->format('Y-m-d'),
            'prestamos_nuevos' => $boletasStats->prestamos_nuevos ?? 0,
            'capital_recuperado' => $stats->capital_recuperado ?? 0,
            'interes_cobrado' => $stats->interes_recuperado ?? 0,
            'interes_recuperado' => $stats->interes_recuperado ?? 0,
            'recargos_cobrados' => $stats->recargos_cobrados ?? 0,
            'bonificaciones' => $bonificaciones ?? 0,
            'entradas_otros' => $entradasOtros,
            'salidas_otros' => $salidasOtros,
            'ventas_joyeria' => $ventasJoyeria,
            'ventas_electronicos' => $ventasElectronicos,
            'boletas_nuevas' => $boletasStats->cant_boletas ?? 0,
            'boletas_liquidadas' => $stats->cant_liquidaciones ?? 0,
            'user_id' => auth()->id() ?? 1,
        ]);
    }
}
