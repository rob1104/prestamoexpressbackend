<?php

namespace App\Http\Controllers;

use App\Models\Abonito;
use App\Models\Boleta;
use App\Models\MovimientosCaja;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Abonitos (pagos parciales en custodia) (SICAe2015: SisCasaEmpeño9959.frm, 0208010614/15, 0208020119).
 */
class AbonitoController extends Controller
{
    public function index(Request $request)
    {
        $query = Abonito::with(['boleta.cliente', 'user'])->orderByDesc('id');

        if ($request->filled('estatus')) {
            $query->where('estatus', $request->estatus);
        } else {
            // Por defecto: reporte de abonitos no aplicados
            $query->where('estatus', 'NO');
        }

        if ($request->filled('boleta_id')) {
            $query->where('boleta_id', $request->boleta_id);
        }

        $items = $query->get();

        return response()->json([
            'total_monto' => round((float) $items->sum('monto'), 2),
            'cantidad' => $items->count(),
            'abonitos' => $items,
        ]);
    }

    public function porBoleta($boletaId)
    {
        $abonitos = Abonito::with('user')
            ->where('boleta_id', $boletaId)
            ->orderByDesc('id')
            ->get();

        $saldoDisponible = round((float) $abonitos->where('estatus', 'NO')->sum('monto'), 2);

        return response()->json([
            'boleta_id' => (int) $boletaId,
            'saldo_disponible' => $saldoDisponible,
            'abonitos' => $abonitos,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'boleta_id' => 'required|exists:boletas,id',
            'monto' => 'required|numeric|min:1',
            'caja_id' => 'nullable|integer',
            'denominaciones' => 'nullable',
        ]);

        return DB::transaction(function () use ($request, $validated) {
            $boleta = Boleta::with('bloqueoActivo')
                ->where('id', $validated['boleta_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($boleta->estatus !== 'PE') {
                return response()->json(['message' => 'Solo se pueden registrar abonitos en boletas vigentes.'], 422);
            }

            if ($boleta->bloqueoActivo) {
                return response()->json(['message' => 'Boleta bloqueada: ' . $boleta->bloqueoActivo->motivo], 422);
            }

            $monto = round((float) $validated['monto'], 2);
            $cajaId = (int) ($validated['caja_id'] ?? 1);
            $userId = Auth::id() ?? 1;

            $denominaciones = $request->denominaciones;
            if (is_string($denominaciones)) {
                $decoded = json_decode($denominaciones, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $denominaciones = $decoded;
                }
            }

            $abonito = Abonito::create([
                'boleta_id' => $boleta->id,
                'caja_id' => $cajaId,
                'user_id' => $userId,
                'monto' => $monto,
                'estatus' => 'NO',
            ]);

            MovimientosCaja::create([
                'caja_id' => $cajaId,
                'boleta_id' => $boleta->id,
                'user_id' => $userId,
                'tipo' => 'ENTRADA',
                'monto' => $monto,
                'denominacion' => $denominaciones,
                'observaciones' => "Abonito en custodia #{$abonito->id} - Boleta #{$boleta->id}",
            ]);

            $saldoDisponible = round((float) Abonito::where('boleta_id', $boleta->id)->where('estatus', 'NO')->sum('monto'), 2);

            return response()->json([
                'message' => 'Abonito registrado en custodia correctamente.',
                'abonito' => $abonito,
                'saldo_disponible' => $saldoDisponible,
            ], 201);
        });
    }

    public function cancelar(Request $request, $id)
    {
        $validated = $request->validate([
            'motivo_cancelacion' => 'required|string|max:200',
        ]);

        return DB::transaction(function () use ($id, $validated) {
            $abonito = Abonito::where('id', $id)->lockForUpdate()->firstOrFail();

            if ($abonito->estatus !== 'NO') {
                return response()->json([
                    'message' => "Solo se pueden cancelar abonitos no aplicados (estatus actual: {$abonito->estatus}).",
                ], 422);
            }

            $motivo = mb_strtoupper(trim($validated['motivo_cancelacion']));
            $abonito->update([
                'estatus' => 'CA',
                'motivo_cancelacion' => $motivo,
                'user_cancelacion_id' => Auth::id(),
                'fecha_cancelacion' => now(),
            ]);

            MovimientosCaja::create([
                'caja_id' => (int) ($abonito->caja_id ?? 1),
                'boleta_id' => $abonito->boleta_id,
                'user_id' => Auth::id(),
                'tipo' => 'SALIDA',
                'monto' => (float) $abonito->monto,
                'observaciones' => "Cancelación abonito #{$abonito->id} - Boleta #{$abonito->boleta_id} ({$motivo})",
            ]);

            return response()->json([
                'message' => 'Abonito cancelado y devuelto de caja correctamente.',
                'abonito' => $abonito,
            ]);
        });
    }

    /**
     * Revierte un abonito ya aplicado ('SI' -> 'NO') (SICAe2015: 0208010614).
     */
    public function revertir(Request $request, $id)
    {
        $validated = $request->validate([
            'motivo_cancelacion' => 'required|string|max:200',
        ]);

        return DB::transaction(function () use ($id, $validated) {
            $abonito = Abonito::where('id', $id)->lockForUpdate()->firstOrFail();

            if ($abonito->estatus !== 'SI') {
                return response()->json([
                    'message' => "Solo se pueden revertir abonitos aplicados (estatus actual: {$abonito->estatus}).",
                ], 422);
            }

            $motivo = mb_strtoupper(trim($validated['motivo_cancelacion']));
            $abonito->update([
                'estatus' => 'NO',
                'pago_id' => null,
                'motivo_cancelacion' => $motivo,
            ]);

            return response()->json([
                'message' => 'Abonito aplicado revertido a custodia correctamente.',
                'abonito' => $abonito,
            ]);
        });
    }
}
