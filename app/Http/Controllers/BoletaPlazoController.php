<?php

namespace App\Http\Controllers;

use App\Models\Boleta;
use App\Models\BoletaPlazo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Gestión de Plazos / Prórrogas de Boletas (SICAe2015: SisCasaEmpeño0208010201-05.frm).
 * Protege una boleta contra adjudicación automática mientras fecha_plazo >= hoy.
 */
class BoletaPlazoController extends Controller
{
    public function index(Request $request)
    {
        $query = BoletaPlazo::with(['boleta.cliente', 'user'])->orderByDesc('id');

        if ($request->filled('estatus')) {
            $query->where('estatus', $request->estatus);
        }

        if ($request->filled('boleta_id')) {
            $query->where('boleta_id', $request->boleta_id);
        }

        return response()->json($query->paginate((int) $request->input('rowsPerPage', 50)));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'boleta_id' => 'required|exists:boletas,id',
            'fecha_plazo' => 'required|date|after_or_equal:today',
            'motivo' => 'nullable|string|max:200',
        ]);

        return DB::transaction(function () use ($validated) {
            $boleta = Boleta::where('id', $validated['boleta_id'])->lockForUpdate()->firstOrFail();

            if ($boleta->estatus !== 'PE') {
                return response()->json(['message' => 'Solo se pueden otorgar plazos a boletas vigentes.'], 422);
            }

            $plazo = BoletaPlazo::create([
                'boleta_id' => $boleta->id,
                'fecha_plazo' => $validated['fecha_plazo'],
                'motivo' => isset($validated['motivo']) ? mb_strtoupper(trim($validated['motivo'])) : null,
                'estatus' => 'A',
                'user_id' => Auth::id(),
            ]);

            return response()->json([
                'message' => 'Plazo / prórroga registrado correctamente.',
                'plazo' => $plazo->load('user'),
            ], 201);
        });
    }

    public function cancelar(Request $request, $id)
    {
        $validated = $request->validate([
            'motivo_cancelacion' => 'required|string|max:200',
        ]);

        return DB::transaction(function () use ($id, $validated) {
            $plazo = BoletaPlazo::where('id', $id)->lockForUpdate()->firstOrFail();

            if ($plazo->estatus === 'C') {
                return response()->json(['message' => 'Este plazo ya fue cancelado.'], 422);
            }

            $plazo->update([
                'estatus' => 'C',
                'user_cancelacion_id' => Auth::id(),
                'motivo_cancelacion' => mb_strtoupper(trim($validated['motivo_cancelacion'])),
                'fecha_cancelacion' => now(),
            ]);

            return response()->json([
                'message' => 'Plazo cancelado correctamente.',
                'plazo' => $plazo,
            ]);
        });
    }
}
