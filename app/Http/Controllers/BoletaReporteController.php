<?php

namespace App\Http\Controllers;

use App\Models\Boleta;
use App\Models\BoletaReporte;
use App\Models\SucursalConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Gestión de Reportes de Extravío de Boletas (SICAe2015: SisCasaEmpeño0208010801.frm).
 */
class BoletaReporteController extends Controller
{
    public function index(Request $request)
    {
        $query = BoletaReporte::with(['boleta.cliente', 'usuario', 'usuarioQuitoReporte'])
            ->orderByDesc('id');

        if ($request->filled('activo')) {
            $query->where('activo', filter_var($request->activo, FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('boleta_id')) {
            $query->where('boleta_id', $request->boleta_id);
        }

        return response()->json($query->paginate((int) $request->input('rowsPerPage', 50)));
    }

    public function reportar(Request $request, $boletaId)
    {
        $validated = $request->validate([
            'motivo_termino' => 'nullable|string|max:10',
        ]);

        return DB::transaction(function () use ($boletaId, $validated) {
            $boleta = Boleta::where('id', $boletaId)->lockForUpdate()->firstOrFail();

            if ($boleta->estatus !== 'PE') {
                return response()->json([
                    'message' => 'Solo se pueden reportar boletas vigentes (estatus actual: ' . $boleta->estatus . ').',
                ], 422);
            }

            $existente = BoletaReporte::where('boleta_id', $boleta->id)
                ->where('activo', true)
                ->lockForUpdate()
                ->first();

            if ($existente) {
                return response()->json(['message' => 'La boleta ya tiene un reporte de extravío activo.'], 422);
            }

            $config = SucursalConfig::first();
            $reporte = BoletaReporte::create([
                'boleta_id' => $boleta->id,
                'usuario_id' => Auth::id(),
                'fecha_reporte' => now()->toDateString(),
                'motivo_termino' => $validated['motivo_termino'] ?? null,
                'activo' => true,
                'pagado' => false,
            ]);

            return response()->json([
                'message' => 'Reporte de extravío registrado correctamente.',
                'costo_reporte' => (float) ($config->costo_reporte_extravio ?? 0),
                'reporte' => $reporte->load('usuario'),
            ], 201);
        });
    }

    public function quitar(Request $request, $boletaId)
    {
        $validated = $request->validate([
            'motivo' => 'required|string|max:120',
        ]);

        return DB::transaction(function () use ($boletaId, $validated) {
            $reporte = BoletaReporte::where('boleta_id', $boletaId)
                ->where('activo', true)
                ->lockForUpdate()
                ->first();

            if (!$reporte) {
                return response()->json(['message' => 'La boleta no tiene un reporte de extravío activo.'], 404);
            }

            $reporte->update([
                'activo' => false,
                'fecha_quito_reporte' => now()->toDateString(),
                'motivo_quito_reporte' => mb_strtoupper(trim($validated['motivo'])),
                'usuario_quito_reporte_id' => Auth::id(),
            ]);

            return response()->json([
                'message' => 'Reporte de extravío retirado correctamente.',
                'reporte' => $reporte->fresh(['usuario', 'usuarioQuitoReporte']),
            ]);
        });
    }
}
