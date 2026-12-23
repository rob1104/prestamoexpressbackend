<?php

namespace App\Http\Controllers;

use App\Models\Abonito;
use App\Models\Adjudicacion;
use App\Models\Boleta;
use App\Models\BoletaBloqueo;
use App\Models\BoletaPago;
use App\Models\BoletaTradicional;
use App\Models\SucursalConfig;
use App\Services\FechaVencimientoService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AdjudicacionController extends Controller
{
    public function __construct(
        private readonly FechaVencimientoService $fechaService,
    ) {}

    public function index()
    {
        $adjudicaciones = Adjudicacion::with(['boleta', 'boleta.cliente', 'boleta.partidas', 'user'])
            ->orderBy('id', 'desc')
            ->get()
            ->map(function ($adj) {
                return [
                    'id' => $adj->id,
                    'boleta_id' => $adj->boleta_id,
                    'folio_adjudicacion' => $adj->folio_adjudicacion,
                    'tipo_adjudicacion' => $adj->tipo_adjudicacion ?? 'MANUAL',
                    'folio_boleta' => $adj->boleta->id ?? null,
                    'cliente_nombre' => $adj->boleta->cliente->nombre ?? 'N/A',
                    'monto_adjudicado' => $adj->monto_adjudicado,
                    'fecha_adjudicacion' => $adj->fecha_adjudicacion,
                    'recuperada_at' => $adj->recuperada_at,
                    'observaciones' => $adj->observaciones,
                    'usuario' => $adj->user->name ?? 'Sistema',
                ];
            });

        return response()->json($adjudicaciones);
    }

    public function buscarBoleta(Request $request, $folio)
    {
        $boleta = Boleta::with([
            'cliente',
            'partidas',
            'categoria',
            'calendarioPagos',
            'tradicional',
            'reporteActivo',
            'bloqueoActivo',
            'plazoActivo',
            'pagos.user',
        ])->find($folio);

        if (!$boleta) {
            return response()->json(['message' => 'Folio no encontrado en el sistema.'], 404);
        }

        $modoDetalle = filter_var($request->query('modo_detalle', false), FILTER_VALIDATE_BOOLEAN);

        if (!$modoDetalle && $boleta->estatus === 'EN') {
            return response()->json(['message' => 'La boleta ya se encuentra adjudicada en el sistema. No se puede volver a adjudicar.'], 400);
        }

        if (!$modoDetalle && $boleta->estatus !== 'PE') {
            return response()->json(['message' => "La boleta tiene estatus {$boleta->estatus}. No puede ser adjudicada."], 400);
        }

        $advertencias = [];
        $valida = true;

        if ($boleta->estatus !== 'PE') {
            $advertencias[] = "La boleta no está en estatus Pendiente (Estatus actual: {$boleta->estatus}).";
            $valida = false;
        }

        $config = SucursalConfig::first();
        $diasAdjudicar = (int) ($config->dias_adjudicar ?? 15);
        $diasVencidos = $this->fechaService->calcularDiasVencidos($boleta->fecha_vencimiento);

        if ($diasVencidos < $diasAdjudicar) {
            $advertencias[] = "Aún no cumple los {$diasAdjudicar} días vencidos requeridos para adjudicación (días vencidos: {$diasVencidos}).";
            $valida = false;
        }

        if ($boleta->bloqueoActivo) {
            $advertencias[] = "La boleta tiene un bloqueo activo: {$boleta->bloqueoActivo->motivo}.";
            $valida = false;
        }

        if ($boleta->plazoActivo) {
            $advertencias[] = "La boleta cuenta con un plazo/prórroga vigente hasta {$boleta->plazoActivo->fecha_plazo->format('d-M-Y')}.";
            $valida = false;
        }

        return response()->json([
            'boleta' => $boleta,
            'dias_vencidos' => $diasVencidos,
            'valida' => $valida,
            'advertencias' => $advertencias,
            'monto_adjudicacion_sugerido' => $boleta->prestamo,
        ]);
    }

    public function adjudicarManual(Request $request)
    {
        $request->validate([
            'boleta_id' => 'required|exists:boletas,id',
            'monto_adjudicado' => 'required|numeric|min:0',
            'observaciones' => 'nullable|string|max:500',
        ]);

        return DB::transaction(function () use ($request) {
            try {
                $boleta = Boleta::with(['bloqueoActivo'])
                    ->where('id', $request->boleta_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($boleta->estatus !== 'PE') {
                    return response()->json([
                        'message' => "Solo se pueden adjudicar boletas vigentes (estatus actual: {$boleta->estatus}).",
                    ], 422);
                }

                if ($boleta->bloqueoActivo) {
                    return response()->json([
                        'message' => "Boleta bloqueada: {$boleta->bloqueoActivo->motivo}. Debe desbloquearla antes de adjudicar.",
                    ], 422);
                }

                $adjudicacion = $this->ejecutarAdjudicacionBoleta(
                    $boleta,
                    (float) $request->monto_adjudicado,
                    'MANUAL',
                    $request->observaciones
                );

                return response()->json([
                    'message' => 'Adjudicación completada exitosamente.',
                    'adjudicacion' => $adjudicacion,
                ]);
            } catch (\Exception $e) {
                Log::error('Error adjudicando boleta: ' . $e->getMessage());
                return response()->json(['message' => 'Error interno al adjudicar: ' . $e->getMessage()], 500);
            }
        });
    }

    /**
     * Vista previa de boletas elegibles para Adjudicación Automática (SICAe2015: 0208010302.frm).
     */
    public function previewAutomatica(Request $request)
    {
        $config = SucursalConfig::first();
        $diasAdjudicar = (int) $request->input('dias_adjudicar', $config->dias_adjudicar ?? 15);
        $fechaCorte = $request->input('fecha_corte', now()->toDateString());

        $elegibles = $this->obtenerBoletasElegiblesAutomatica($diasAdjudicar, $fechaCorte);

        return response()->json([
            'dias_adjudicar' => $diasAdjudicar,
            'fecha_corte' => $fechaCorte,
            'total_boletas' => $elegibles->count(),
            'monto_total' => round((float) $elegibles->sum('prestamo'), 2),
            'boletas' => $elegibles->values(),
        ]);
    }

    /**
     * Ejecución en lote de Adjudicación Automática (respetando plazos vigentes y bloqueos).
     */
    public function ejecutarAutomatica(Request $request)
    {
        $config = SucursalConfig::first();
        $diasAdjudicar = (int) $request->input('dias_adjudicar', $config->dias_adjudicar ?? 15);
        $fechaCorte = $request->input('fecha_corte', now()->toDateString());

        return DB::transaction(function () use ($diasAdjudicar, $fechaCorte) {
            $elegibles = $this->obtenerBoletasElegiblesAutomatica($diasAdjudicar, $fechaCorte);
            $adjudicadas = [];

            foreach ($elegibles as $item) {
                $boleta = Boleta::where('id', $item->id)->lockForUpdate()->first();
                if (!$boleta || $boleta->estatus !== 'PE') {
                    continue;
                }

                $adj = $this->ejecutarAdjudicacionBoleta(
                    $boleta,
                    (float) $boleta->prestamo,
                    'AUTOMATICA',
                    "Adjudicación automática (corte {$fechaCorte}, >= {$diasAdjudicar} días vencidos)"
                );
                $adjudicadas[] = $adj->id;
            }

            return response()->json([
                'message' => 'Adjudicación automática completada.',
                'cantidad_adjudicadas' => count($adjudicadas),
                'adjudicaciones_ids' => $adjudicadas,
            ]);
        });
    }

    /**
     * Recuperación / Reversión controlada de boleta adjudicada (SICAe2015: 0208010304.frm).
     */
    public function revertirAdjudicacion($id)
    {
        return DB::transaction(function () use ($id) {
            try {
                $adjudicacion = Adjudicacion::where('id', $id)->lockForUpdate()->firstOrFail();
                $boleta = Boleta::where('id', $adjudicacion->boleta_id)->lockForUpdate()->firstOrFail();

                if ($boleta->estatus !== 'EN') {
                    return response()->json(['message' => 'La boleta asociada no está en estatus adjudicado.'], 400);
                }

                $hoy = now();
                $boleta->update(['estatus' => 'PE']);

                BoletaTradicional::where('boleta_id', $boleta->id)
                    ->where('estatus', 'EN')
                    ->update(['estatus' => 'PE']);

                DB::table('calendario_pagos')
                    ->where('boleta_id', $boleta->id)
                    ->where('estatus', 'EN')
                    ->update(['estatus' => 'PE', 'updated_at' => $hoy]);

                BoletaPago::where('boleta_id', $boleta->id)
                    ->where('estatus', 'EN')
                    ->update(['estatus' => 'PE', 'updated_at' => $hoy]);

                // Revivir abonitos absorbidos en esta adjudicación
                Abonito::where('boleta_id', $boleta->id)
                    ->where('estatus', 'AD')
                    ->update(['estatus' => 'NO']);

                $adjudicacion->update([
                    'recuperada_at' => $hoy,
                    'user_recuperacion_id' => Auth::id() ?? 1,
                ]);

                return response()->json(['message' => 'Adjudicación recuperada/revertida exitosamente.']);
            } catch (\Exception $e) {
                Log::error('Error revirtiendo adjudicacion: ' . $e->getMessage());
                return response()->json(['message' => 'Error interno al revertir: ' . $e->getMessage()], 500);
            }
        });
    }

    private function obtenerBoletasElegiblesAutomatica(int $diasAdjudicar, string $fechaCorte)
    {
        $corte = Carbon::parse($fechaCorte)->startOfDay();
        $fechaLimite = $corte->copy()->subDays($diasAdjudicar)->format('Y-m-d');

        return Boleta::with(['cliente', 'categoria'])
            ->where('estatus', 'PE')
            ->whereDate('fecha_vencimiento', '<=', $fechaLimite)
            ->whereDoesntHave('bloqueoActivo')
            ->whereDoesntHave('plazoActivo')
            ->orderBy('fecha_vencimiento')
            ->get();
    }

    private function ejecutarAdjudicacionBoleta(
        Boleta $boleta,
        float $monto,
        string $tipo,
        ?string $observaciones
    ): Adjudicacion {
        $hoy = now();
        $folioAdj = 'ADJ-' . $hoy->format('Ymd') . '-' . str_pad((string) $boleta->id, 6, '0', STR_PAD_LEFT);

        $adjudicacion = Adjudicacion::create([
            'boleta_id' => $boleta->id,
            'folio_adjudicacion' => $folioAdj,
            'tipo_adjudicacion' => $tipo,
            'user_id' => Auth::id() ?? 1,
            'observaciones' => $observaciones,
            'monto_adjudicado' => $monto,
            'fecha_adjudicacion' => $hoy,
        ]);

        // No sobrescribir cancelada_at (reservado para cancelaciones)
        $boleta->update(['estatus' => 'EN']);

        BoletaTradicional::where('boleta_id', $boleta->id)
            ->where('estatus', 'PE')
            ->update(['estatus' => 'EN']);

        DB::table('calendario_pagos')
            ->where('boleta_id', $boleta->id)
            ->where('estatus', 'PE')
            ->update(['estatus' => 'EN', 'updated_at' => $hoy]);

        BoletaPago::where('boleta_id', $boleta->id)
            ->where('estatus', 'PE')
            ->update(['estatus' => 'EN', 'updated_at' => $hoy]);

        // SICAe2015: absorber abonitos no aplicados al adjudicar (Aplicado = 'AD')
        Abonito::where('boleta_id', $boleta->id)
            ->where('estatus', 'NO')
            ->update(['estatus' => 'AD']);

        return $adjudicacion;
    }

    /**
     * Recuperar una boleta adjudicada como préstamo nuevo (SICAe2015: SisCasaEmpeño9929.frm).
     */
    public function recuperarComoPrestamo(Request $request, $boletaId)
    {
        return DB::transaction(function () use ($request, $boletaId) {
            $boleta = Boleta::with('partidas')->where('id', $boletaId)->lockForUpdate()->firstOrFail();

            if ($boleta->estatus !== 'EN') {
                return response()->json([
                    'message' => 'Solo se pueden recuperar boletas adjudicadas (estatus EN).',
                ], 422);
            }

            $adj = Adjudicacion::where('boleta_id', $boleta->id)->latest('id')->lockForUpdate()->first();
            if ($adj) {
                $adj->update([
                    'recuperada_at' => now(),
                    'user_recuperacion_id' => Auth::id() ?? 1,
                    'observaciones' => trim(($adj->observaciones ?? '') . ' [Recuperada como préstamo nuevo]'),
                ]);
            }

            // Revivir abonitos absorbidos al adjudicar
            Abonito::where('boleta_id', $boleta->id)
                ->where('estatus', 'AD')
                ->update(['estatus' => 'NO']);

            // Reutilizar la lógica de copia de boleta para abrir el nuevo folio
            $nuevaResp = app(BoletaController::class)->copiar($request, $boleta->id);
            $payload = $nuevaResp->getData(true);

            return response()->json([
                'message' => 'Boleta adjudicada recuperada como préstamo nuevo.',
                'boleta_adjudicada_id' => $boleta->id,
                'boleta_nueva' => $payload['boleta_nueva'] ?? null,
            ], 201);
        });
    }
}
