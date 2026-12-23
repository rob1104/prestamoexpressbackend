<?php

namespace App\Http\Controllers;

use App\Models\DiaFestivo;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DiaFestivoController extends Controller
{
    public function index()
    {
        return response()->json(
            DiaFestivo::orderBy('mes')->orderBy('dia')->get()
        );
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'dia' => [
                'required',
                'integer',
                'min:1',
                'max:31',
                Rule::unique('dias_festivos')->where(fn ($q) => $q->where('mes', $request->mes)),
            ],
            'mes' => 'required|integer|min:1|max:12',
            'descripcion' => 'required|string|max:120',
            'activo' => 'boolean',
        ]);

        $festivo = DiaFestivo::create([
            'dia' => $validated['dia'],
            'mes' => $validated['mes'],
            'descripcion' => mb_strtoupper(trim($validated['descripcion'])),
            'activo' => $validated['activo'] ?? true,
        ]);

        return response()->json([
            'message' => 'Día festivo registrado correctamente.',
            'data' => $festivo,
        ], 201);
    }

    public function update(Request $request, DiaFestivo $diaFestivo)
    {
        $validated = $request->validate([
            'dia' => [
                'required',
                'integer',
                'min:1',
                'max:31',
                Rule::unique('dias_festivos')
                    ->ignore($diaFestivo->id)
                    ->where(fn ($q) => $q->where('mes', $request->mes)),
            ],
            'mes' => 'required|integer|min:1|max:12',
            'descripcion' => 'required|string|max:120',
            'activo' => 'boolean',
        ]);

        $diaFestivo->update([
            'dia' => $validated['dia'],
            'mes' => $validated['mes'],
            'descripcion' => mb_strtoupper(trim($validated['descripcion'])),
            'activo' => $validated['activo'] ?? $diaFestivo->activo,
        ]);

        return response()->json([
            'message' => 'Día festivo actualizado correctamente.',
            'data' => $diaFestivo,
        ]);
    }

    public function destroy(DiaFestivo $diaFestivo)
    {
        $diaFestivo->delete();

        return response()->json(['message' => 'Día festivo eliminado correctamente.']);
    }
}
