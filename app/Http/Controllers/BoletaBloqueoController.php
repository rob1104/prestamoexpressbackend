<?php

namespace App\Http\Controllers;

use App\Models\Boleta;
use App\Models\BoletaBloqueo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Gestión de Bloqueos de Boletas (SICAe2015: SisCasaEmpeño0208010804.frm).
 */
class BoletaBloqueoController extends Controller
{
    public function index(Request $request)
    {
        $query = BoletaBloqueo::with(['boleta.cliente', 'usuario', 'usuarioDesbloqueo'])
            ->orderByDesc('id');

        if ($request->filled('activo')) {
            $query->where('activo', filter_var($request->activo, FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('boleta_id')) {
            $query->where('boleta_id', $request->boleta_id);
        }

        return response()->json($query->paginate((int) $request->input('rowsPerPage', 50)));
    }

    public function bloquear(Request $request, $boletaId)
    {
        $validated = $request->validate([
            'motivo' => 'required|string|max:120',
        ]);

        return DB::transaction(function () use ($boletaId, $validated) {
            $boleta = Boleta::where('id', $boletaId)->lockForUpdate()->firstOrFail();

            if ($boleta->estatus !== 'PE') {
                return response()->json([
                    'message' => 'Solo se pueden bloquear boletas vigentes (estatus actual: ' . $boleta->estatus . ').',
                ], 422);
            }

            $existente = BoletaBloqueo::where('boleta_id', $boleta->id)
                ->where('activo', true)
                ->lockForUpdate()
                ->first();

            if ($existente) {
                return response()->json(['message' => 'Esta boleta ya cuenta con un bloqueo activo.'], 422);
            }

            $bloqueo = BoletaBloqueo::create([
                'boleta_id' => $boleta->id,
                'motivo' => mb_strtoupper(trim($validated['motivo'])),
                'usuario_id' => Auth::id(),
                'activo' => true,
            ]);

            return response()->json([
                'message' => 'Boleta bloqueada correctamente.',
                'bloqueo' => $bloqueo->load('usuario'),
            ], 201);
        });
    }

    public function desbloquear(Request $request, $boletaId)
    {
        $validated = $request->validate([
            'motivo_desbloqueo' => 'required|string|max:120',
        ]);

        return DB::transaction(function () use ($boletaId, $validated) {
            $bloqueo = BoletaBloqueo::where('boleta_id', $boletaId)
                ->where('activo', true)
                ->lockForUpdate()
                ->first();

            if (!$bloqueo) {
                return response()->json(['message' => 'La boleta no tiene ningún bloqueo activo.'], 404);
            }

            $bloqueo->update([
                'activo' => false,
                'motivo_desbloqueo' => mb_strtoupper(trim($validated['motivo_desbloqueo'])),
                'usuario_desbloqueo_id' => Auth::id(),
                'desbloqueado_at' => now(),
            ]);

            return response()->json([
                'message' => 'Boleta desbloqueada correctamente.',
                'bloqueo' => $bloqueo->fresh(['usuario', 'usuarioDesbloqueo']),
            ]);
        });
    }
}
